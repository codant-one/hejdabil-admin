<?php

namespace App\Services;

use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

use Carbon\CarbonInterface;

use App\Models\AdminNotification;
use App\Models\Agreement;
use App\Models\Billing;
use App\Models\Brand;
use App\Models\CarModel;
use App\Models\Client;
use App\Models\Country;
use App\Models\Currency;
use App\Models\Document;
use App\Models\HelpCategory;
use App\Models\HelpVideo;
use App\Models\Invoice;
use App\Models\Note;
use App\Models\Payout;
use App\Models\Plan;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\SupplierActivity;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Models\Vehicle;

/**
 * Rules of the trash, shared by the trash page and the scheduled cleanup. A trash
 * entry is the activity recorded when a record was deleted.
 */
class TrashService
{
    public const MODULES = [
        'users_admin' => User::class,
        'roles' => Role::class,
        'users' => Supplier::class, // Team member activities store the supplier id as entity_id
        'suppliers' => Supplier::class,
        'suppliers_invoices' => SupplierInvoice::class,
        'clients' => Client::class,
        'billings' => Billing::class,
        'vehicles' => Vehicle::class,
        'agreements' => Agreement::class,
        'documents' => Document::class,
        'notes' => Note::class,
        'payouts' => Payout::class,
        'brands' => Brand::class,
        'models' => CarModel::class,
        'invoices' => Invoice::class,
        'currencies' => Currency::class,
        'countries' => Country::class,
        'plans' => Plan::class,
        'help_categories' => HelpCategory::class,
        'help_videos' => HelpVideo::class,
        'notifications' => AdminNotification::class, // Broadcasts sent by administrators
    ];

    // Removing these from the trash only hides the entry, the record is kept
    public const NOT_PURGEABLE_MODULES = [
        'users',
        'users_admin',
        'clients',
    ];

    public const STATE_ACTIVE = 2;

    public const STATE_REMOVED = 5;

    /**
     * Returns the record of a delete activity only while it is still in the trash,
     * so no other activity can be used to force delete or restore a live record.
     */
    public function findTrashedItem(SupplierActivity $activity)
    {
        $moduleClass = self::MODULES[$activity->entity_type] ?? null;

        if (
            !$moduleClass
            || !str_starts_with(strtolower((string) $activity->action_type), 'delete')
            || (int) $activity->state_id === self::STATE_REMOVED
        ) {
            return null;
        }

        return $moduleClass::onlyTrashed()->find($activity->entity_id);
    }

    /**
     * Restrict the query to activities whose entity (entity_type + entity_id)
     * points to a record that exists and has deleted_at NOT NULL.
     * entity_type is resolved to its model through self::MODULES.
     */
    public function applyTrashedEntityFilter($query): void
    {
        $activitiesTable = (new SupplierActivity())->getTable();

        $query->where(function ($trashedQuery) use ($activitiesTable) {
            $hasCondition = false;

            foreach (self::MODULES as $entityType => $modelClass) {
                // Models without soft deletes can never be in the trash
                if (!in_array(SoftDeletes::class, class_uses_recursive($modelClass), true)) {
                    continue;
                }

                $model = new $modelClass();
                $table = $model->getTable();
                $keyName = $model->getKeyName();
                $deletedAtColumn = $model->getDeletedAtColumn();

                $trashedQuery->orWhere(function ($moduleQuery) use ($activitiesTable, $entityType, $table, $keyName, $deletedAtColumn) {
                    $moduleQuery
                        ->where($activitiesTable . '.entity_type', $entityType)
                        ->whereExists(function ($existsQuery) use ($activitiesTable, $table, $keyName, $deletedAtColumn) {
                            $existsQuery
                                ->selectRaw('1')
                                ->from($table)
                                ->whereColumn($table . '.' . $keyName, $activitiesTable . '.entity_id')
                                ->whereNotNull($table . '.' . $deletedAtColumn);
                        });
                });

                $hasCondition = true;
            }

            if (!$hasCondition) {
                $trashedQuery->whereRaw('1 = 0');
            }
        });
    }

    /**
     * Entries of every user whose record was deleted on or before the given date. The
     * age comes from the record, since an old activity may belong to an earlier deletion.
     */
    public function expiredEntries(CarbonInterface $cutoff): Collection
    {
        $query = SupplierActivity::query()
            ->where('action_type', 'LIKE', 'delete%')
            ->where('entity_type', '!=', 'trash')
            ->where('state_id', self::STATE_ACTIVE)
            ->orderByDesc('id');

        $this->applyTrashedEntityFilter($query);

        return $query->get()->filter(function (SupplierActivity $activity) use ($cutoff) {
            $item = $this->findTrashedItem($activity);

            return $item && $item->{$item->getDeletedAtColumn()}->lte($cutoff);
        });
    }

    /**
     * Permanently deletes the record of a trash entry, unless its module only hides the
     * entry. Returns the tables that prevent it, in which case nothing is deleted.
     */
    public function purgeTrashedItem(SupplierActivity $activity, $item): array
    {
        if ($this->keepsRecord($activity)) {
            return [];
        }

        $blockingTables = $this->blockingTables($activity, $item);

        if (empty($blockingTables)) {
            if (method_exists($item, 'purgeItem')) {
                $item::purgeItem($item->getKey(), $this->metadata($activity));
            }

            $item->forceDelete();
        }

        return $blockingTables;
    }

    /**
     * Tables that currently prevent removing the entry.
     */
    public function blockingTables(SupplierActivity $activity, $item): array
    {
        if ($this->keepsRecord($activity)) {
            return [];
        }

        return (new TrashDependencyService())
            ->blockingTables($item, $this->metadata($activity)->agreement_ids ?? []);
    }

    public function keepsRecord(SupplierActivity $activity): bool
    {
        return in_array($activity->entity_type, self::NOT_PURGEABLE_MODULES, true);
    }

    /**
     * Takes the entry out of the trash and, when the record was really deleted, records
     * who removed it. Automatic removals are recorded without a user.
     */
    public function closeEntry(SupplierActivity $activity, bool $automatic = false): void
    {
        $fields = [
            'id',
            'user_id',
            'entity_id',
            'state_id',
            'entity_type',
            'action_type',
            'title',
            'description',
            'icon',
            'route',
            'metadata'
        ];

        $oldValues = $activity->only($fields);
        $title = $this->metadata($activity)->title ?? $activity->title;

        $activity->state_id = self::STATE_REMOVED;
        $activity->update();

        // The record is kept, so there is no deletion to record
        if ($this->keepsRecord($activity)) {
            return;
        }

        $removal = [
            // Keep the owner, so the supplier also sees what happened with its records
            'supplier_id' => $activity->supplier_id,
            'entity_id' => $activity->id,
            'entity_type' => 'trash',
            'action_type' => 'delete_trash',
            'title' => $title,
            'description' => $automatic
                ? 'Registret har tagits bort automatiskt.'
                : 'Registret har tagits bort.',
            'icon' => 'custom-waste',
            'metadata' => json_encode([
                'activity_id' => $activity->id,
                'title' => $title,
                'old_values' => $oldValues
            ])
        ];

        // createActivity needs a logged in user, which the scheduled cleanup doesn't have
        if ($automatic) {
            SupplierActivity::create($removal + ['user_id' => null]);
        } else {
            SupplierActivity::createActivity($removal);
        }

        SupplierActivity::where('entity_id', $activity->id)
            ->where('entity_type', 'trash')
            ->update(['route' => null]);
    }

    /**
     * Removes the given entries with the same rules as removing them one by one.
     * Returns how many were removed and the ones that stay in the trash.
     */
    public function removeEntries(Collection $entries, bool $automatic = false): array
    {
        $pending = $entries->collect();
        $removed = 0;

        // Removing a record can release others that depended on it, so retry while it helps
        do {
            $removedInPass = 0;

            foreach ($pending as $key => $activity) {
                if ($this->removeEntry($activity, $automatic)) {
                    $pending->forget($key);
                    $removedInPass++;
                }
            }

            $removed += $removedInPass;
        } while ($removedInPass > 0 && $pending->isNotEmpty());

        return ['removed' => $removed, 'kept' => $pending->values()];
    }

    /**
     * A failure keeps the entry in the trash without stopping the others.
     */
    private function removeEntry(SupplierActivity $activity, bool $automatic): bool
    {
        try {
            return DB::transaction(function () use ($activity, $automatic) {
                $item = $this->findTrashedItem($activity);

                if ($item) {
                    if (!empty($this->purgeTrashedItem($activity, $item))) {
                        return false;
                    }
                } elseif (!$this->wasPurged($activity)) {
                    return false;
                }

                $this->closeEntry($activity, $automatic);

                return true;
            });
        } catch(\Illuminate\Database\QueryException $ex) {
            Log::warning('Trash entry '.$activity->id.' could not be removed: '.$ex->getMessage());

            return false;
        }
    }

    /**
     * True when the record went away along with another one, such as a model with its brand.
     */
    private function wasPurged(SupplierActivity $activity): bool
    {
        $moduleClass = self::MODULES[$activity->entity_type] ?? null;

        return $moduleClass !== null
            && $moduleClass::withTrashed()->whereKey($activity->entity_id)->doesntExist();
    }

    // Null unless the entry stored a JSON object: older or empty metadata may be a list
    private function metadata(SupplierActivity $activity): ?object
    {
        $metadata = json_decode($activity->metadata ?? 'null');

        return is_object($metadata) ? $metadata : null;
    }
}

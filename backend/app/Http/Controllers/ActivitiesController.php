<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\SoftDeletes;

use Spatie\Permission\Middlewares\PermissionMiddleware;

use App\Services\ActivityMetadataResolver;
use App\Services\CacheService;
use App\Services\TrashDependencyService;

use App\Models\SupplierActivity;
use App\Models\User;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\Client;
use App\Models\Billing;
use App\Models\Vehicle;
use App\Models\Agreement;
use App\Models\Document;
use App\Models\Payout;
use App\Models\Brand;
use App\Models\CarModel;
use App\Models\Invoice;
use App\Models\Currency;
use App\Models\Country;
use App\Models\Plan;
use App\Models\HelpCategory;
use App\Models\HelpVideo;
use App\Models\Note;
use App\Models\AdminNotification;

use Illuminate\Broadcasting\Broadcasters\NullBroadcaster;

class ActivitiesController extends Controller
{
    private const PLAN_GATED_FEATURES = [
        'clients',
        'suppliers',
        'billings',
        'invoices',
        'stock',
        'sold',
        'agreements',
        'signed-documents',
        'payouts',
        'notes',
        'my-team',
    ];

    private const MODULES = [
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
    private const NOT_PURGEABLE_MODULES = [
        'users',
        'users_admin',
        'clients',
    ];

    private const STATE_REMOVED = 5;

    public function __construct()
    {
        $this->middleware(PermissionMiddleware::class . ':view trash|administrator')->only(['destroy', 'restoreItem', 'emptyTrash']);
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $activityMetadataResolver = new ActivityMetadataResolver();

            $limit = $request->has('limit') ? $request->limit : 10;
        
            $query = SupplierActivity::with([
                                'user' => fn($u) => $u->select('id', 'name', 'last_name', 'email', 'avatar', 'deleted_at')->withTrashed(),
                                'user.userDetail:user_id,avatar_id,logo',
                                'supplier' => fn($s) => $s->select('id', 'user_id', 'deleted_at')->withTrashed(),
                                'supplier.user:id,name,last_name,deleted_at'
                            ])
                            ->where(function ($actionQuery) use ($request) {
                                if ($request->has('action')) {
                                    $actionQuery->where('action_type', 'LIKE', '%' . $request->action . '%');
                                    
                                    //Para no mostrar los eventos de la papelera (trash) 
                                    //cuando se filtra por delete, es decir cuando se usa el index en la papelera
                                    if ($request->action === 'delete') {
                                        $actionQuery->where('entity_type', '!=' ,'trash');

                                        // Only keep activities whose referenced record is still soft deleted
                                        $this->applyTrashedEntityFilter($actionQuery);
                                    }
                                }
                            })
                            ->where(function ($stateQuery) use ($request) {
                                if ($request->has('state_id')) {
                                    $stateQuery->where('state_id', $request->state_id);
                                }
                            })
                            ->applyFilters(
                                $request->only([
                                    'search',
                                    'orderByField',
                                    'orderBy',
                                    'supplier_id',
                                    'user_id',
                                    'module',
                                    'action',
                                    'date_from',
                                    'date_to',
                                ])
                            )
                            ->where(function ($activitiesQuery) {
                                    $activitiesQuery
                                        ->whereRaw("LOWER(action_type) NOT LIKE ?", ['%update%'])
                                    ->orWhereNull('metadata')
                                    ->orWhereRaw('JSON_VALID(metadata) = 0')
                                    ->orWhereRaw("JSON_EXTRACT(metadata, '$.old_values') IS NULL")
                                    ->orWhereRaw("JSON_EXTRACT(metadata, '$.new_values') IS NULL")
                                    ->orWhereRaw("JSON_EXTRACT(metadata, '$.old_values') <> JSON_EXTRACT(metadata, '$.new_values')");
                            });


            $this->applyPermissionFilters($query);

            if ($limit == -1) {
                $allActivities = $query->get();
                $activities = new \Illuminate\Pagination\LengthAwarePaginator(
                    $allActivities,
                    $allActivities->count(),
                    max($allActivities->count(), 1),
                    1
                );
            } else {
                $activities = $query->paginate($limit);
            }

            $activities->setCollection(
                $activityMetadataResolver->enrichCollection($activities->getCollection())
            );

            // Skip Supplier appended attributes: only the related user name is needed
            $activities->getCollection()->each(fn ($activity) => $activity->supplier?->setAppends([]));

            $supplier_id = null;
            $current_supplier_id = null;

            if(Auth::check() && Auth::user()->getRoleNames()[0] === 'Supplier') {
                $supplier_id = Auth::user()->supplier->id;
                $current_supplier_id = Auth::user()->supplier->id;
            } else if(Auth::check() && Auth::user()->getRoleNames()[0] === 'User') {
                $supplier_id = Auth::user()->supplier->boss_id;
                $current_supplier_id = Auth::user()->supplier->id;
            }

            if (
                Auth::check()
                && (
                    Auth::user()->getRoleNames()[0] === 'Supplier'
                    || Auth::user()->getRoleNames()[0] === 'User'
                )
            ) {
                $users = CacheService::getActiveUsersSuppliers($supplier_id, $current_supplier_id);
            } else {
                $users = CacheService::getActiveAdministratorUsers();
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'activities' => $activities,
                    'activitiesTotalCount' => $activities->total(),
                    'suppliers' => CacheService::getActiveSuppliers(),
                    'users' => $users
                ]
            ]);

        } catch(\Illuminate\Database\QueryException $ex) {
            return response()->json([
              'success' => false,
              'message' => 'database_error',
              'exception' => $ex->getMessage()
            ], 500);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show($id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, $id): JsonResponse
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {
        try {

            $activity = SupplierActivity::with([
                                'user' => fn($u) => $u->select('id', 'name', 'last_name', 'email', 'avatar', 'deleted_at')->withTrashed(),
                                'user.userDetail:user_id,avatar_id,logo'
                            ])->find($id);
        
            if (!$activity || !$this->canManageTrashActivity($activity))
                return response()->json([
                    'success' => false,
                    'feedback' => 'not_found',
                    'message' => 'Registret hittades inte'
                ], 404);

            $itemToDelete = $this->findTrashedItem($activity);

            if (!$itemToDelete)
                return response()->json([
                    'success' => false,
                    'feedback' => 'not_found',
                    'message' => 'Registret som skulle tas bort hittades inte i papperskorgen'
                ], 404);

            $blockingTables = $this->purgeTrashedItem($activity, $itemToDelete);

            if (!empty($blockingTables))
                return response()->json([
                    'success' => false,
                    'feedback' => 'has_dependencies',
                    'message' => 'Registret kan inte tas bort permanent eftersom andra poster fortfarande använder det.',
                    'data' => [
                        'dependencies' => $blockingTables
                    ]
                ], 409);

            $this->closeTrashEntry($activity);

            return response()->json([
                'success' => true,
                'data' => [ 
                    'activity' => $activity
                ]
            ], 200);

        } catch(\Illuminate\Database\QueryException $ex) {
            return response()->json([
                'success' => false,
                'message' => 'database_error',
                'exception' => $ex->getMessage()
            ], 500);
        }
    }

    /**
     * Removes every entry of the user's trash, with the same rules as removing them one
     * by one. The filters of the page are not applied.
     */
    public function emptyTrash(): JsonResponse
    {
        try {

            $pending = $this->trashEntries();
            $removed = 0;

            // Removing a record can release others that depended on it, so retry while it helps
            do {
                $removedInPass = 0;

                foreach ($pending as $key => $activity) {
                    if ($this->removeInBulk($activity)) {
                        $pending->forget($key);
                        $removedInPass++;
                    }
                }

                $removed += $removedInPass;
            } while ($removedInPass > 0 && $pending->isNotEmpty());

            return response()->json([
                'success' => true,
                'data' => [
                    'removed' => $removed,
                    'kept' => $pending->count()
                ]
            ], 200);

        } catch(\Illuminate\Database\QueryException $ex) {
            return response()->json([
                'success' => false,
                'message' => 'database_error',
                'exception' => $ex->getMessage()
            ], 500);
        }
    }

    /**
     * Restore deleted Item
     */
    public function restoreItem($id): JsonResponse
    {
        try {

            $activity = SupplierActivity::find($id);

            if (!$activity || !$this->canManageTrashActivity($activity))
                return response()->json([
                    'success' => false,
                    'feedback' => 'not_found',
                    'message' => 'Registret hittades inte'
                ], 404);

            $itemToRestore = $this->findTrashedItem($activity);

            if (!$itemToRestore)
                return response()->json([
                    'success' => false,
                    'feedback' => 'not_found',
                    'message' => 'Registret som skulle återställas hittades inte i papperskorgen'
                ], 404);

            $idToRestore = $activity->entity_id;
            $moduleClass = self::MODULES[$activity->entity_type];

            $itemToRestore->restore();
            $activity->update(['state_id' => 1]);

            $metadata = json_decode($activity->metadata);   
            $title = $metadata->title ?? $activity->title;

            if (method_exists($moduleClass, 'restoreItem')) {
                $moduleClass::restoreItem($idToRestore, $metadata);
            }

            SupplierActivity::createActivity([
                'supplier_id' => $activity->supplier_id,
                'entity_id' => $activity->id,
                'entity_type' => 'trash',
                'action_type' => 'update_trash',
                'title' => $title.' återställt',
                'description' => 'Ett borttaget register har återställts.',
                'icon' => 'custom-waste',
                'route' => null,
                'metadata' => json_encode([
                    'activity_id' => $activity->id,
                    'title' => $title.' återställt',
                ])
            ]);

            return response()->json([
                'success' => true,
                'data' => [ 
                    'activity' => $activity
                ]
            ], 200);

        } catch(\Illuminate\Database\QueryException $ex) {
            return response()->json([
                'success' => false,
                'message' => 'database_error',
                'exception' => $ex->getMessage()
            ], 500);
        }
    }

    /**
     * Permanently deletes the record of a trash entry, unless its module only hides the
     * entry. Returns the tables that prevent it, in which case nothing is deleted.
     */
    private function purgeTrashedItem(SupplierActivity $activity, $item): array
    {
        if (in_array($activity->entity_type, self::NOT_PURGEABLE_MODULES, true)) {
            return [];
        }

        $deletionMetadata = json_decode($activity->metadata ?? 'null');

        $blockingTables = (new TrashDependencyService())
            ->blockingTables($item, $deletionMetadata->agreement_ids ?? []);

        if (empty($blockingTables)) {
            if (method_exists($item, 'purgeItem')) {
                $item::purgeItem($item->getKey(), $deletionMetadata);
            }

            $item->forceDelete();
        }

        return $blockingTables;
    }

    /**
     * Takes the entry out of the trash and, when the record was really deleted, records
     * who removed it.
     */
    private function closeTrashEntry(SupplierActivity $activity): void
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
        $metadata = json_decode($activity->metadata);
        $title = $metadata->title ?? $activity->title;

        $activity->state_id = self::STATE_REMOVED;
        $activity->update();

        // The record is kept, so there is no deletion to record
        if (in_array($activity->entity_type, self::NOT_PURGEABLE_MODULES, true)) {
            return;
        }

        SupplierActivity::createActivity([
            // Keep the owner, so the supplier also sees what an administrator did with its records
            'supplier_id' => $activity->supplier_id,
            'entity_id' => $activity->id,
            'entity_type' => 'trash',
            'action_type' => 'delete_trash',
            'title' => $title,
            'description' => 'Registret har tagits bort.',
            'icon' => 'custom-waste',
            'metadata' => json_encode([
                'activity_id' => $activity->id,
                'title' => $title,
                'old_values' => $oldValues
            ])
        ]);

        SupplierActivity::where('entity_id', $activity->id)
            ->where('entity_type', 'trash')
            ->update(['route' => null]);
    }

    /**
     * Every entry the user sees in the trash, without the filters of the page.
     */
    private function trashEntries()
    {
        $query = SupplierActivity::query()
            ->where('action_type', 'LIKE', '%delete%')
            ->where('entity_type', '!=', 'trash')
            ->where('state_id', 2)
            ->applyFilters([]) // Suppliers and their team only get their own records
            ->orderByDesc('id');

        $this->applyTrashedEntityFilter($query);
        $this->applyPermissionFilters($query);

        return $query->get()->filter(fn ($activity) => $this->canManageTrashActivity($activity));
    }

    /**
     * Removes one entry while emptying the trash. A failure keeps it there without
     * stopping the others.
     */
    private function removeInBulk(SupplierActivity $activity): bool
    {
        try {
            return DB::transaction(function () use ($activity) {
                $item = $this->findTrashedItem($activity);

                if ($item) {
                    if (!empty($this->purgeTrashedItem($activity, $item))) {
                        return false;
                    }
                } elseif (!$this->wasPurged($activity)) {
                    return false;
                }

                $this->closeTrashEntry($activity);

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

    /**
     * Suppliers and their team can only act on their own records, the same scope
     * the listing applies. Other roles are limited by the permission middleware.
     */
    private function canManageTrashActivity(SupplierActivity $activity): bool
    {
        $user = Auth::user();

        if ($user->hasAnyRole(['SuperAdmin', 'Administrator'])) {
            return true;
        }

        if (!$user->hasAnyRole(['Supplier', 'User'])) {
            return true;
        }

        $supplierId = $this->getCurrentSupplierId();

        return (int) $activity->supplier_id === $supplierId;
    }

    /**
     * Returns the record of a delete activity only while it is still in the trash,
     * so no other activity can be used to force delete or restore a live record.
     */
    private function findTrashedItem(SupplierActivity $activity)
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
    private function applyTrashedEntityFilter($query): void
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

    private function getCurrentSupplierId(): int
    {
        $user = Auth::user();
        $role = $user->getRoleNames()[0] ?? null;

        return match ($role) {
            'Supplier' => $user?->supplier?->id,
            'User' => $user?->supplier?->boss_id,
            default => $user?->supplier?->id,
        };
    }

    private function applyPermissionFilters($query): void
    {
        $user = Auth::user();

        if (!$user) {
            $query->whereRaw('1 = 0');

            return;
        }

        if ($user->hasAnyRole(['SuperAdmin', 'Administrator']) || $user->can('administrator')) {
            return;
        }

        $query->where(function ($permissionQuery) use ($user) {
            $hasVisibilityCondition = false;

            $allowEntityType = function (string $entityType) use ($permissionQuery, &$hasVisibilityCondition) {
                $permissionQuery->orWhere('entity_type', $entityType);
                $hasVisibilityCondition = true;
            };

            if ($this->canViewWithPlan($user, 'agreements'))
                $allowEntityType('agreements');

            if ($this->canViewWithPlan($user, 'billings'))
                $allowEntityType('billings');

            if ($this->canViewWithPlan($user, 'clients'))
                $allowEntityType('clients');
            
            if ($this->canViewWithPlan($user, 'suppliers'))
                $allowEntityType('suppliers');

            if ($this->canViewWithPlan($user, 'my-team'))
                $allowEntityType('users');

            if ($this->canViewWithPlan($user, 'trash'))
                $allowEntityType('trash');

            if ($this->canViewWithPlan($user, 'payouts'))
                $allowEntityType('payouts');

            if ($this->canViewWithPlan($user, 'notes')) {
                $allowEntityType('notes');
                $allowEntityType('comment_notes');
            }

            if ($this->canViewWithPlan($user, 'signed-documents'))
                $allowEntityType('documents');

            if ($this->canViewWithPlan($user, 'sold')) {
                $permissionQuery->orWhere(function ($vehicleQuery) {
                    $vehicleQuery
                        ->where('entity_type', 'vehicles')
                        ->whereRaw("LOWER(COALESCE(action_type, '')) = ?", ['sell_vehicle']);
                });

                $hasVisibilityCondition = true;
            }

            if ($this->canViewWithPlan($user, 'stock')) {
                $permissionQuery->orWhere(function ($vehicleQuery) {
                    $vehicleQuery
                        ->where('entity_type', 'vehicles')
                        ->whereRaw("LOWER(COALESCE(action_type, '')) <> ?", ['sell_vehicle']);
                });

                $hasVisibilityCondition = true;
            }

            if (!$hasVisibilityCondition)
                $permissionQuery->whereRaw('1 = 0');
        });
    }

    private function canViewWithPlan($user, string $subject): bool
    {
        if (!$user->can('view ' . $subject)) {
            return false;
        }

        return $this->hasPlanFeatureAccess($user, $subject);
    }

    private function hasPlanFeatureAccess($user, string $subject): bool
    {
        $role = $user->getRoleNames()[0] ?? null;
        $normalizedSubject = strtolower(trim($subject));

        if (!in_array($normalizedSubject, self::PLAN_GATED_FEATURES, true)) {
            return true;
        }

        if ($role !== 'Supplier' && $role !== 'User') {
            return true;
        }

        $supplierSource = $role === 'User'
            ? $user?->supplier?->boss
            : $user?->supplier;

        if (!$supplierSource?->plan_id) {
            return false;
        }

        if ($normalizedSubject === 'payouts' && $role === 'Supplier' && (int) ($supplierSource?->is_payout ?? 0) !== 1) {
            return false;
        }

        $supplierSource->loadMissing([
            'plan.features:id,name',
            'plan.featurePlans.feature:id,name',
        ]);

        $directFeatures = collect($supplierSource?->plan?->features ?? [])
            ->map(fn ($feature) => strtolower(trim((string) ($feature->name ?? ''))));

        $pivotFeatures = collect($supplierSource?->plan?->featurePlans ?? [])
            ->map(fn ($item) => strtolower(trim((string) ($item?->feature?->name ?? ''))));

        $planFeatures = $directFeatures
            ->merge($pivotFeatures)
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($planFeatures)) {
            return false;
        }

        return in_array($normalizedSubject, $planFeatures, true);
    }
}

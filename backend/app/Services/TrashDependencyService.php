<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

use App\Models\Agreement;
use App\Models\Billing;
use App\Models\Brand;
use App\Models\CarModel;
use App\Models\Country;
use App\Models\Currency;
use App\Models\HelpCategory;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\Vehicle;

/**
 * A force delete triggers the database cascades, so it must be refused while other
 * records still reference the item. Rows owned by the item (comments, tasks, tokens,
 * pivots...) are not listed: they are meant to disappear with it.
 *
 * Some records can't even be sent to the trash while in use, because others need them.
 *
 * The queries skip the model scopes on purpose: soft deleted rows count too, since
 * the cascade would remove them and they must be complete when restored.
 */
class TrashDependencyService
{
    // Models that can't be sent to the trash while in use
    private const BLOCKED_WHILE_IN_USE = [
        CarModel::class,
        Currency::class,
        Country::class,
        Plan::class,
        Invoice::class,
    ];

    // Tables whose "detail" JSON holds invoice lines made of {id, value} pairs
    private const INVOICE_LINE_TABLES = [
        'billings',
        'supplier_invoices',
    ];

    // Line ids the invoice forms reserve for the discount percentage and its flag
    private const DISCOUNT_LINE_IDS = [5, 6];

    // Swedish names shown to the user when a deletion is refused
    private const TABLE_LABELS = [
        'models' => 'modeller',
        'vehicles' => 'fordon',
        'offers' => 'offerter',
        'commission_vehicles' => 'förmedlingar',
        'agreements' => 'avtal (även i papperskorgen)',
        'clients' => 'kunder',
        'agreement_clients' => 'avtalskunder',
        'vehicle_clients' => 'fordonskunder',
        'suppliers' => 'leverantörer',
        'archived_contacts' => 'arkiverade kontakter',
        'billings' => 'fakturor',
        'supplier_invoices' => 'leverantörsfakturor',
    ];

    /** model => [[table, column], ...] */
    private const DEPENDENCIES = [
        CarModel::class => [
            ['vehicles', 'model_id'],
            ['offers', 'model_id'],
            ['commission_vehicles', 'model_id'],
        ],
        Currency::class => [
            ['vehicles', 'currency_purchase_id'],
            ['vehicles', 'currency_sale_id'],
            ['agreements', 'currency_id'],
            ['offers', 'currency_id'],
            ['commission_vehicles', 'currency_id'],
        ],
        Country::class => [
            ['clients', 'country_id'],
            ['agreement_clients', 'country_id'],
            ['vehicle_clients', 'country_id'],
        ],
        Plan::class => [
            ['suppliers', 'plan_id'],
            ['archived_contacts', 'plan_id'],
        ],
        Supplier::class => [
            ['suppliers', 'boss_id'],
            ['clients', 'supplier_id'],
            ['billings', 'supplier_id'],
            ['agreements', 'supplier_id'],
            ['vehicles', 'supplier_id'],
            ['documents', 'supplier_id'],
            ['notes', 'supplier_id'],
            ['payouts', 'supplier_id'],
            ['supplier_invoices', 'supplier_id'],
            ['commissions', 'supplier_id'],
            ['offers', 'supplier_id'],
        ],
        Billing::class => [
            ['billings', 'credit_id'],
        ],
        SupplierInvoice::class => [
            ['supplier_invoices', 'credit_id'],
        ],
        Agreement::class => [],
        Role::class => [
            ['model_has_roles', 'role_id'],
        ],
    ];

    /**
     * Returns the names of the tables that still reference the item. The owned agreement
     * ids are those hidden with a vehicle, which are purged along with it.
     */
    public function blockingTables(Model $item, array $ownedAgreementIds = []): array
    {
        if ($item instanceof Vehicle) {
            // Any other agreement has its own life, e.g. one deleted earlier and still in the trash
            return Agreement::withTrashed()
                ->relatedToVehicle($item)
                ->whereNotIn('id', $ownedAgreementIds)
                ->exists() ? ['agreements'] : [];
        }

        if ($item instanceof HelpCategory) {
            // Videos already in the trash go away with their category
            return $item->videos()->exists() ? ['help_videos'] : [];
        }

        if ($item instanceof Brand) {
            // Models already in the trash go away with their brand, unless they are in use
            return array_merge(
                $item->models()->exists() ? ['models'] : [],
                $this->brandUsageTables($item)
            );
        }

        return $this->referencingTables($item);
    }

    /**
     * Returns the names of the tables that prevent sending the item to the trash.
     */
    public function softDeleteBlockingTables(Model $item): array
    {
        if ($item instanceof Brand) {
            return $this->brandUsageTables($item);
        }

        return in_array(get_class($item), self::BLOCKED_WHILE_IN_USE, true)
            ? $this->referencingTables($item)
            : [];
    }

    /**
     * Readable list of the tables, used to explain why a deletion was refused.
     */
    public function describe(array $tables): string
    {
        return implode(', ', array_map(fn ($table) => self::TABLE_LABELS[$table] ?? $table, $tables));
    }

    private function referencingTables(Model $item): array
    {
        if ($item instanceof Invoice) {
            return $this->invoiceAttributeUsageTables($item);
        }

        $blocking = [];

        foreach (self::DEPENDENCIES[get_class($item)] ?? [] as [$table, $column]) {
            if (DB::table($table)->where($column, $item->getKey())->exists()) {
                $blocking[] = $table;
            }
        }

        return array_values(array_unique($blocking));
    }

    /**
     * Invoice attributes have no foreign key: their ids are stored inside each invoice line.
     * The quotes of a text typed by the user are escaped, so they can't match.
     */
    private function invoiceAttributeUsageTables(Invoice $attribute): array
    {
        // Every line has these ids, but they hold the discount: the forms overwrite
        // whatever an attribute with the same id would have stored there
        if (in_array((int) $attribute->id, self::DISCOUNT_LINE_IDS, true)) {
            return [];
        }

        return array_values(array_filter(
            self::INVOICE_LINE_TABLES,
            fn ($table) => DB::table($table)
                ->where('detail', 'LIKE', '%{"id":'.(int) $attribute->id.',%')
                ->exists()
        ));
    }

    /**
     * A brand is in use when any of its models is.
     */
    private function brandUsageTables(Brand $brand): array
    {
        return array_values(array_filter(
            array_column(self::DEPENDENCIES[CarModel::class], 0),
            fn ($table) => DB::table($table)
                ->whereIn('model_id', fn ($query) => $query
                    ->select('id')->from('models')->where('brand_id', $brand->id))
                ->exists()
        ));
    }
}

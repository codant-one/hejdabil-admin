<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Force deleting a record must never take other modules down with it.
     * Cascades of rows owned by their parent are left untouched, as well as the
     * supplier, user and client ones, which suppliers:delete-account relies on.
     *
     * table => [column => [referenced table, new delete rule]]
     */
    private const FOREIGN_KEYS = [
        'vehicles' => [
            'agreement_purchase_id' => ['agreements', 'set null'],
            'agreement_sale_id' => ['agreements', 'set null'],
            'model_id' => ['models', 'restrict'],
            'currency_purchase_id' => ['currencies', 'restrict'],
            'currency_sale_id' => ['currencies', 'restrict'],
        ],
        'agreements' => [
            // Cancelling a sale deletes the vehicle client, the agreement must survive it
            'vehicle_client_id' => ['vehicle_clients', 'set null'],
            'vehicle_payment_id' => ['vehicle_payments', 'set null'],
            'vehicle_interchange_id' => ['vehicles', 'set null'],
            'currency_id' => ['currencies', 'restrict'],
        ],
        'models' => [
            'brand_id' => ['brands', 'restrict'],
        ],
        'offers' => [
            'model_id' => ['models', 'restrict'],
            'currency_id' => ['currencies', 'restrict'],
        ],
        'commission_vehicles' => [
            'model_id' => ['models', 'restrict'],
            'currency_id' => ['currencies', 'restrict'],
        ],
        'clients' => [
            'country_id' => ['countries', 'restrict'],
        ],
        'agreement_clients' => [
            'country_id' => ['countries', 'restrict'],
        ],
        'vehicle_clients' => [
            'country_id' => ['countries', 'restrict'],
        ],
        'suppliers' => [
            'plan_id' => ['plans', 'restrict'],
        ],
        'archived_contacts' => [
            'plan_id' => ['plans', 'restrict'],
        ],
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $this->replaceForeignKeys();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $this->replaceForeignKeys('cascade');
    }

    private function replaceForeignKeys(?string $forcedRule = null): void
    {
        foreach (self::FOREIGN_KEYS as $tableName => $columns) {
            Schema::table($tableName, function (Blueprint $table) use ($columns, $forcedRule) {
                foreach ($columns as $column => [$referencedTable, $rule]) {
                    $table->dropForeign([$column]);
                    $table->foreign($column)
                        ->references('id')
                        ->on($referencedTable)
                        ->onDelete($forcedRule ?? $rule);
                }
            });
        }
    }
};

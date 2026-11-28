<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

use App\Models\Agreement;
use App\Models\Vehicle;

class LinkAgreementsToVehicles extends Command
{
    /**
     * Vehicle column to fill for each agreement type.
     * Other agreement types (commission, offer) are ignored.
     */
    private const COLUMNS = [
        1 => 'agreement_sale_id',
        2 => 'agreement_purchase_id',
    ];

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'vehicles:link-agreements
                            {--dry-run : Show what would change without saving anything}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Link existing sales and purchase agreements to their vehicles';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        if (!Schema::hasColumns('vehicles', array_values(self::COLUMNS))) {
            $this->error('Missing columns in the vehicles table. Run "php artisan migrate" first.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        // Soft deleted agreements are excluded by the model
        $agreements = Agreement::with([
                'vehicle_client.vehicle' => fn ($query) => $query->withTrashed()
            ])
            ->whereIn('agreement_type_id', array_keys(self::COLUMNS))
            ->orderBy('id')
            ->get();

        $this->info("Sales and purchase agreements found: {$agreements->count()}");

        $links = [];
        $withoutVehicle = [];
        $duplicates = [];
        $supplierMismatches = [];

        foreach ($agreements as $agreement) {
            $vehicle = $agreement->vehicle_client?->vehicle;

            if (!$vehicle) {
                $withoutVehicle[] = [$agreement->id, $agreement->agreement_type_id, $agreement->vehicle_client_id ?? '-'];
                continue;
            }

            $column = self::COLUMNS[(int) $agreement->agreement_type_id];

            // reg_num is only unique per supplier, so the agreement and the vehicle must share it.
            // A null supplier_id (admin) only matches another null.
            if ($agreement->supplier_id != $vehicle->supplier_id
                || is_null($agreement->supplier_id) !== is_null($vehicle->supplier_id)) {
                $supplierMismatches[] = [
                    $agreement->id,
                    $agreement->supplier_id ?? 'null',
                    $vehicle->id,
                    $vehicle->reg_num,
                    $vehicle->supplier_id ?? 'null',
                    $column,
                    $vehicle->{$column} ?? 'null',
                ];
                continue;
            }

            $key = $vehicle->id . '|' . $column;

            // Agreements are sorted by id, so the most recent one wins
            if (isset($links[$key])) {
                $duplicates[] = [$vehicle->id, $vehicle->reg_num, $column, $links[$key]['agreement_id'], $agreement->id];
            }

            $links[$key] = [
                'vehicle' => $vehicle,
                'column' => $column,
                'agreement_id' => $agreement->id,
            ];
        }

        $updated = 0;
        $unchanged = 0;
        $conflicts = [];

        DB::transaction(function () use ($links, $dryRun, &$updated, &$unchanged, &$conflicts) {
            foreach ($links as ['vehicle' => $vehicle, 'column' => $column, 'agreement_id' => $agreementId]) {
                $current = $vehicle->{$column};

                if ((int) $current === (int) $agreementId) {
                    $unchanged++;
                    continue;
                }

                // Never overwrite a relation that already has a different value
                if ($current !== null) {
                    $conflicts[] = [$vehicle->id, $vehicle->reg_num, $column, $current, $agreementId];
                    continue;
                }

                if (!$dryRun) {
                    // Base query keeps updated_at untouched
                    Vehicle::withTrashed()
                        ->whereKey($vehicle->id)
                        ->toBase()
                        ->update([$column => $agreementId]);
                }

                $updated++;
            }
        });

        if ($withoutVehicle) {
            $this->warn('Agreements without a related vehicle (skipped):');
            $this->table(['agreement id', 'type', 'vehicle_client_id'], $withoutVehicle);
        }

        if ($supplierMismatches) {
            $this->warn('Agreements and vehicles from different suppliers (skipped, check them manually):');
            $this->table(
                ['agreement id', 'agreement supplier', 'vehicle id', 'reg_num', 'vehicle supplier', 'column', 'stored value'],
                $supplierMismatches
            );
        }

        if ($duplicates) {
            $this->warn('Vehicles with more than one agreement of the same type (the most recent is used):');
            $this->table(['vehicle id', 'reg_num', 'column', 'discarded agreement', 'newer agreement'], $duplicates);
        }

        if ($conflicts) {
            $this->warn('Vehicles already linked to another agreement (not modified):');
            $this->table(['vehicle id', 'reg_num', 'column', 'current value', 'found agreement'], $conflicts);
        }

        $this->info(($dryRun ? 'Relations to be updated: ' : 'Relations updated: ') . $updated);
        $this->info("Relations already correct: {$unchanged}");

        if ($dryRun) {
            $this->comment('Dry run: nothing was saved.');
        }

        return self::SUCCESS;
    }
}

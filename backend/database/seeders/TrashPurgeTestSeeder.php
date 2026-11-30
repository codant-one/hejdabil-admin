<?php

namespace Database\Seeders;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;

use Carbon\Carbon;

use App\Models\Brand;
use App\Models\CarModel;
use App\Models\Client;
use App\Models\Country;
use App\Models\Currency;
use App\Models\Supplier;
use App\Models\SupplierActivity;
use App\Models\User;

/**
 * Test data for the trash:purge-expired command. It is not part of DatabaseSeeder:
 * php artisan db:seed --class=TrashPurgeTestSeeder
 */
class TrashPurgeTestSeeder extends Seeder
{
    private const PREFIX = '[TEST TRASH]';

    private int $authorId;

    private array $summary = [];

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('This seeder creates fake data and cannot run in production.');

            return;
        }

        $this->authorId = User::role(['SuperAdmin', 'Administrator'])->orderBy('id')->value('id')
            ?? User::orderBy('id')->value('id');

        $this->seedExpiredBrand();
        $this->seedExpiredCountry();
        $this->seedExpiredCurrency();
        $this->seedExpiredClient();
        $this->seedBlockedBrand();
        $this->seedRecentBrand();

        $this->command?->table(['Record', 'Days in trash', 'Expected after trash:purge-expired'], $this->summary);
    }

    private function seedExpiredBrand(): void
    {
        $brand = Brand::create(['name' => self::PREFIX.' Expired brand']);
        $model = CarModel::create(['brand_id' => $brand->id, 'name' => self::PREFIX.' Model of expired brand']);
        $this->trash($model, 40);
        $this->trash($brand, 40);

        $this->activity($brand, 'brands', 'delete_brand', "Märke {$brand->name} borttagen", 40, [
            'model_ids' => [$model->id],
        ]);
        $this->expect($brand->name, 40, 'Deleted with its model, new automatic activity');
    }

    private function seedExpiredCountry(): void
    {
        $country = Country::create(['name' => self::PREFIX.' Expired country']);
        $this->trash($country, 35);

        $this->activity($country, 'countries', 'delete_country', "Land {$country->name} borttagen", 35);
        $this->expect($country->name, 35, 'Deleted, new automatic activity');
    }

    private function seedExpiredCurrency(): void
    {
        $currency = Currency::create(['name' => self::PREFIX.' Expired currency', 'code' => 'TST', 'flag' => '']);
        $this->trash($currency, 31);

        $this->activity($currency, 'currencies', 'delete_currency', "Valuta {$currency->name} borttagen", 31);
        $this->expect($currency->name, 31, 'Deleted, new automatic activity');
    }

    // Clients are kept: only their trash entry is removed
    private function seedExpiredClient(): void
    {
        $supplier = Supplier::whereNull('boss_id')->orderBy('id')->first();

        $client = Client::create([
            'user_id' => $supplier?->user_id ?? $this->authorId,
            'supplier_id' => $supplier?->id,
            'fullname' => self::PREFIX.' Expired client',
            'email' => 'test-trash-client@example.com',
            'address' => 'Testgatan 1',
            'street' => 'Teststad',
            'postal_code' => '12345',
        ]);
        $this->trash($client, 45);

        $this->activity($client, 'clients', 'delete_client', "Kund {$client->fullname} borttagen", 45, [
            'previous_state_id' => 2,
        ], $supplier?->id);
        $this->expect($client->fullname, 45, 'Client kept, entry hidden, NO new activity');
    }

    // A live model keeps the brand in use
    private function seedBlockedBrand(): void
    {
        $brand = Brand::create(['name' => self::PREFIX.' Blocked brand']);
        CarModel::create(['brand_id' => $brand->id, 'name' => self::PREFIX.' Live model']);
        $this->trash($brand, 40);

        $this->activity($brand, 'brands', 'delete_brand', "Märke {$brand->name} borttagen", 40);
        $this->expect($brand->name, 40, 'Stays in the trash (in use)');
    }

    private function seedRecentBrand(): void
    {
        $brand = Brand::create(['name' => self::PREFIX.' Recent brand']);
        $this->trash($brand, 10);

        $this->activity($brand, 'brands', 'delete_brand', "Märke {$brand->name} borttagen", 10);
        $this->expect($brand->name, 10, 'Stays in the trash (too recent)');
    }

    private function trash(Model $record, int $days): void
    {
        $record->delete();

        $record->newQueryWithoutScopes()
            ->whereKey($record->getKey())
            ->update(['deleted_at' => Carbon::now()->subDays($days)]);
    }

    private function activity(
        Model $record,
        string $entityType,
        string $actionType,
        string $title,
        int $days,
        array $metadata = [],
        ?int $supplierId = null
    ): void {
        $date = Carbon::now()->subDays($days);

        SupplierActivity::forceCreate([
            'user_id' => $this->authorId,
            'supplier_id' => $supplierId,
            'state_id' => 2,
            'entity_id' => $record->getKey(),
            'entity_type' => $entityType,
            'action_type' => $actionType,
            'title' => $title,
            'description' => 'Testdata för automatisk rensning av papperskorgen.',
            'icon' => 'custom-waste',
            'metadata' => json_encode($metadata),
            'created_at' => $date,
            'updated_at' => $date,
        ]);
    }

    private function expect(string $record, int $days, string $result): void
    {
        $this->summary[] = [$record, $days, $result];
    }
}

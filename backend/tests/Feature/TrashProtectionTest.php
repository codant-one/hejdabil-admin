<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckUserInactivity;
use App\Http\Middleware\EnforceSubscriptionReadOnly;
use App\Http\Middleware\VerifyJwt;
use App\Models\Agreement;
use App\Models\Brand;
use App\Models\CarModel;
use App\Models\Invoice;
use App\Models\Role;
use App\Models\SupplierActivity;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\TrashDependencyService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TrashProtectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
        ]);
        DB::purge('sqlite');

        // Read by the permission middleware
        foreach (['roles', 'permissions'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('guard_name');
                $table->timestamps();
            });
        }

        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        Schema::create('brands', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('logo')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('models', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('brand_id');
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });

        // Tables that keep a model in use
        foreach (['offers', 'commission_vehicles'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('model_id')->nullable();
            });
        }

        Schema::create('vehicles', function (Blueprint $table) {
            $table->id();
            foreach (['model_id', 'agreement_purchase_id', 'agreement_sale_id'] as $column) {
                $table->unsignedBigInteger($column)->nullable();
            }
            $table->string('file')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('agreements', function (Blueprint $table) {
            $table->id();
            foreach (['vehicle_client_id', 'vehicle_payment_id', 'vehicle_interchange_id'] as $column) {
                $table->unsignedBigInteger($column)->nullable();
            }
            $table->string('file')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        foreach (['vehicle_clients', 'vehicle_payments', 'vehicle_documents'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('vehicle_id');
                $table->string('file')->nullable();
            });
        }

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });

        foreach (['billings', 'supplier_invoices'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->text('detail')->nullable();
            });
        }

        // Loaded along with the activity returned by the controller
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('email')->nullable();
            $table->string('avatar')->nullable();
            $table->softDeletes();
        });

        Schema::create('user_details', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('avatar_id')->nullable();
            $table->string('logo')->nullable();
        });

        Schema::create('supplier_activities', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->unsignedBigInteger('state_id')->default(2);
            $table->unsignedBigInteger('entity_id');
            $table->string('entity_type');
            $table->string('action_type');
            $table->string('title');
            $table->string('description');
            $table->string('icon');
            $table->string('route')->nullable();
            $table->text('metadata')->nullable();
            $table->timestamps();
        });

        $this->withoutMiddleware([
            VerifyJwt::class,
            CheckUserInactivity::class,
            EnforceSubscriptionReadOnly::class,
            ThrottleRequests::class,
        ]);

        Storage::fake('public');
        $this->actingAsRole('Administrator');
    }

    private function actingAsRole(string $role): void
    {
        $actor = new User();
        $actor->id = 99;
        $actor->setRelation('roles', collect([new Role(['name' => $role, 'guard_name' => 'api'])]));
        $this->actingAs($actor, 'api');
    }

    private function allowTrash(): void
    {
        Gate::before(fn ($user, $ability) => $ability === 'view trash');
    }

    private function makeBrand(): Brand
    {
        Storage::disk('public')->put('brands/logo.png', 'logo');

        return Brand::create(['name' => 'Volvo', 'logo' => 'brands/logo.png']);
    }

    // Also grants the delete permissions of the modules
    private function allowAll(): void
    {
        Gate::before(fn () => true);
    }

    private function makeModel(Brand $brand, string $name): CarModel
    {
        return CarModel::create(['brand_id' => $brand->id, 'name' => $name]);
    }

    private function useModel(CarModel $model): void
    {
        DB::table('vehicles')->insert(['model_id' => $model->id]);
    }

    private function makeActivity(int $entityId, string $actionType = 'delete_brand', string $entityType = 'brands'): SupplierActivity
    {
        return SupplierActivity::create([
            'user_id' => 99,
            'entity_id' => $entityId,
            'entity_type' => $entityType,
            'action_type' => $actionType,
            'title' => 'Märke',
            'description' => 'Märke',
            'icon' => 'custom-auto',
        ]);
    }

    public function test_trash_routes_require_the_trash_permission(): void
    {
        Gate::before(fn () => false);
        $brand = $this->makeBrand();
        $brand->delete();
        $activity = $this->makeActivity($brand->id);

        $this->deleteJson("/api/activities/{$activity->id}")->assertForbidden();
        $this->postJson("/api/activities/trash/restore/{$activity->id}")->assertForbidden();

        $this->assertNotNull(Brand::onlyTrashed()->find($brand->id));
    }

    public function test_a_live_record_cannot_be_force_deleted(): void
    {
        $this->allowTrash();
        $brand = $this->makeBrand();
        $activity = $this->makeActivity($brand->id);

        $this->deleteJson("/api/activities/{$activity->id}")->assertNotFound();

        $this->assertNotNull(Brand::find($brand->id));
    }

    public function test_only_delete_activities_can_purge_a_trashed_record(): void
    {
        $this->allowTrash();
        $brand = $this->makeBrand();
        $brand->delete();
        $activity = $this->makeActivity($brand->id, 'create_brand');

        $this->deleteJson("/api/activities/{$activity->id}")->assertNotFound();

        $this->assertNotNull(Brand::withTrashed()->find($brand->id));
    }

    public function test_a_supplier_cannot_manage_records_of_others(): void
    {
        $this->allowTrash();
        $brand = $this->makeBrand();
        $brand->delete();
        $activity = $this->makeActivity($brand->id);
        $activity->update(['supplier_id' => 5]);

        $this->actingAsRole('Supplier');
        $supplier = new \App\Models\Supplier();
        $supplier->id = 6;
        auth()->user()->setRelation('supplier', $supplier);

        $this->deleteJson("/api/activities/{$activity->id}")->assertNotFound();
        $this->postJson("/api/activities/trash/restore/{$activity->id}")->assertNotFound();

        $this->assertNotNull(Brand::onlyTrashed()->find($brand->id));
    }

    public function test_a_record_in_use_cannot_be_purged_even_by_trashed_dependencies(): void
    {
        $this->allowTrash();
        $brand = $this->makeBrand();
        $model = $this->makeModel($brand, 'XC90');
        $this->useModel($model);
        $model->delete();
        $brand->delete();
        $activity = $this->makeActivity($brand->id);

        $this->deleteJson("/api/activities/{$activity->id}")
            ->assertStatus(409)
            ->assertJsonPath('feedback', 'has_dependencies')
            ->assertJsonPath('data.dependencies', ['vehicles']);

        $this->assertNotNull(Brand::onlyTrashed()->find($brand->id));
        Storage::disk('public')->assertExists('brands/logo.png');
    }

    public function test_a_brand_with_a_model_in_use_cannot_be_trashed(): void
    {
        $this->allowAll();
        $brand = $this->makeBrand();
        $model = $this->makeModel($brand, 'XC90');
        $this->useModel($model);

        $this->deleteJson("/api/brands/{$brand->id}")
            ->assertStatus(409)
            ->assertJsonPath('data.dependencies', ['vehicles']);
        $this->deleteJson("/api/models/{$model->id}")->assertStatus(409);

        $this->assertNotNull(Brand::find($brand->id));
        $this->assertNotNull(CarModel::find($model->id));
        $this->assertSame(0, SupplierActivity::count());
    }

    public function test_restoring_a_brand_brings_back_only_the_models_deleted_with_it(): void
    {
        $this->allowAll();
        $brand = $this->makeBrand();
        $deletedBefore = $this->makeModel($brand, 'V40');
        $deletedBefore->delete();
        $hiddenWithBrand = $this->makeModel($brand, 'XC90');

        $this->deleteJson("/api/brands/{$brand->id}")->assertOk();
        $this->assertNull(CarModel::find($hiddenWithBrand->id));

        $activity = SupplierActivity::where('action_type', 'delete_brand')->firstOrFail();
        $this->postJson("/api/activities/trash/restore/{$activity->id}")->assertOk();

        $this->assertNotNull(CarModel::find($hiddenWithBrand->id));
        $this->assertNull(CarModel::find($deletedBefore->id));
    }

    public function test_restoring_a_model_brings_back_its_brand_with_the_hidden_models(): void
    {
        $this->allowAll();
        $brand = $this->makeBrand();
        $deletedBefore = $this->makeModel($brand, 'V40');
        $deletedBefore->delete();
        $modelActivity = $this->makeActivity($deletedBefore->id, 'delete_model', 'models');
        $hiddenWithBrand = $this->makeModel($brand, 'XC90');
        $this->deleteJson("/api/brands/{$brand->id}")->assertOk();

        $this->postJson("/api/activities/trash/restore/{$modelActivity->id}")->assertOk();

        $this->assertNotNull(Brand::find($brand->id));
        $this->assertNotNull(CarModel::find($deletedBefore->id));
        $this->assertNotNull(CarModel::find($hiddenWithBrand->id));
        $this->assertSame(1, (int) SupplierActivity::where('action_type', 'delete_brand')->value('state_id'));
    }

    public function test_purging_a_brand_also_removes_its_unused_models(): void
    {
        $this->allowAll();
        $brand = $this->makeBrand();
        $model = $this->makeModel($brand, 'XC90');
        $this->deleteJson("/api/brands/{$brand->id}")->assertOk();

        $activity = SupplierActivity::where('action_type', 'delete_brand')->firstOrFail();
        $this->deleteJson("/api/activities/{$activity->id}")->assertOk();

        $this->assertNull(Brand::withTrashed()->find($brand->id));
        $this->assertNull(CarModel::withTrashed()->find($model->id));
    }

    // A vehicle with a sale agreement and another where it is the trade-in
    private function makeVehicleWithAgreements(): array
    {
        $vehicle = Vehicle::forceCreate([]);
        $clientId = DB::table('vehicle_clients')->insertGetId(['vehicle_id' => $vehicle->id]);

        return [$vehicle, [
            Agreement::forceCreate(['vehicle_client_id' => $clientId])->id,
            Agreement::forceCreate(['vehicle_interchange_id' => $vehicle->id])->id,
        ]];
    }

    // Same information VehicleController::destroy stores before deleting
    private function trashVehicle(Vehicle $vehicle): SupplierActivity
    {
        $agreementIds = Agreement::relatedToVehicle($vehicle)->pluck('id')->all();
        Vehicle::deleteVehicle($vehicle->id);

        $activity = $this->makeActivity($vehicle->id, 'delete_vehicle', 'vehicles');
        $activity->update(['metadata' => json_encode(['agreement_ids' => $agreementIds])]);

        return $activity;
    }

    public function test_a_vehicle_takes_its_agreements_to_the_trash_and_brings_them_back(): void
    {
        $this->allowTrash();
        [$vehicle, $agreementIds] = $this->makeVehicleWithAgreements();
        $unrelated = Agreement::forceCreate([]);
        [, $otherAgreementIds] = $this->makeVehicleWithAgreements();

        $activity = $this->trashVehicle($vehicle);

        $this->assertSame(0, Agreement::whereIn('id', $agreementIds)->count());
        $this->assertSame(3, Agreement::whereIn('id', [$unrelated->id, ...$otherAgreementIds])->count());
        // The agreements get no trash entry of their own
        $this->assertSame(0, SupplierActivity::where('entity_type', 'agreements')->count());

        $this->postJson("/api/activities/trash/restore/{$activity->id}")->assertOk();

        $this->assertNotNull(Vehicle::find($vehicle->id));
        $this->assertSame(2, Agreement::whereIn('id', $agreementIds)->count());
    }

    public function test_an_agreement_deleted_earlier_stays_in_the_trash_after_restoring_the_vehicle(): void
    {
        $this->allowTrash();
        [$vehicle, [$deletedBefore, $hidden]] = $this->makeVehicleWithAgreements();
        Agreement::deleteAgreement($deletedBefore);

        $activity = $this->trashVehicle($vehicle);

        // It has its own trash entry, so the vehicle can't be purged before it
        $this->deleteJson("/api/activities/{$activity->id}")
            ->assertStatus(409)
            ->assertJsonPath('data.dependencies', ['agreements']);

        $this->postJson("/api/activities/trash/restore/{$activity->id}")->assertOk();

        $this->assertNotNull(Agreement::find($hidden));
        $this->assertNotNull(Agreement::onlyTrashed()->find($deletedBefore));
    }

    public function test_purging_a_vehicle_also_removes_the_agreements_deleted_with_it(): void
    {
        $this->allowTrash();
        [$vehicle, $agreementIds] = $this->makeVehicleWithAgreements();
        $activity = $this->trashVehicle($vehicle);

        $this->deleteJson("/api/activities/{$activity->id}")->assertOk();

        $this->assertNull(Vehicle::withTrashed()->find($vehicle->id));
        $this->assertSame(0, Agreement::withTrashed()->whereIn('id', $agreementIds)->count());
    }

    public function test_an_invoice_attribute_used_in_an_invoice_line_cannot_be_trashed(): void
    {
        $this->allowAll();
        $used = Invoice::create(['name' => 'Antal']);
        // Never used, although its id is the start of another one and appears in a typed text
        $unused = Invoice::forceCreate(['id' => 10, 'name' => 'Ny']);
        DB::table('supplier_invoices')->insert(['detail' => json_encode([[
            ['id' => $used->id, 'value' => '{"id":10,'],
            ['id' => 100, 'value' => 1],
        ]])]);

        $this->deleteJson("/api/invoices/{$used->id}")
            ->assertStatus(409)
            ->assertJsonPath('data.dependencies', ['supplier_invoices'])
            ->assertJsonPath('data.used_by', 'leverantörsfakturor');

        $this->assertNotNull(Invoice::find($used->id));
        $this->assertSame([], (new TrashDependencyService())->softDeleteBlockingTables($unused));
    }

    public function test_the_discount_fields_of_a_line_do_not_keep_an_attribute_in_use(): void
    {
        // Same shape the invoice forms store: 5 is the discount and 6 its flag
        DB::table('billings')->insert(['detail' => json_encode([[
            ['id' => 1, 'value' => 'Bil'],
            ['id' => 5, 'value' => 0],
            ['id' => 6, 'value' => false],
        ]])]);

        foreach ([5, 6] as $id) {
            $attribute = Invoice::forceCreate(['id' => $id, 'name' => 'Ny']);

            $this->assertSame([], (new TrashDependencyService())->softDeleteBlockingTables($attribute));
        }
    }

    // The listing looks into the table of every module, so all of them must exist
    private function createModuleTables(): void
    {
        $tables = [
            'suppliers', 'clients', 'documents', 'notes', 'payouts', 'currencies', 'countries', 'plans',
            'help_categories', 'help_videos', 'admin_notifications', 'roles', 'billings', 'supplier_invoices',
        ];

        foreach ($tables as $name) {
            if (!Schema::hasTable($name)) {
                Schema::create($name, function (Blueprint $table) {
                    $table->id();
                    $table->timestamps();
                    $table->softDeletes();
                });
            } elseif (!Schema::hasColumn($name, 'deleted_at')) {
                Schema::table($name, fn (Blueprint $table) => $table->softDeletes());
            }
        }
    }

    public function test_emptying_the_trash_follows_the_rules_of_removing_one_by_one(): void
    {
        $this->allowTrash();
        $this->createModuleTables();

        $brand = $this->makeBrand();
        $brand->delete();
        $brandActivity = $this->makeActivity($brand->id);

        // Still used by a vehicle, so it has to stay
        $used = $this->makeBrand();
        $this->useModel($this->makeModel($used, 'XC90'));
        $used->delete();
        $usedActivity = $this->makeActivity($used->id);

        // Users are kept: only their entry leaves the trash
        $userId = DB::table('users')->insertGetId(['deleted_at' => now()]);
        $userActivity = $this->makeActivity($userId, 'delete_user', 'users_admin');

        $this->deleteJson('/api/activities/trash/empty')
            ->assertOk()
            ->assertJsonPath('data.removed', 2)
            ->assertJsonPath('data.kept', 1);

        $this->assertNull(Brand::withTrashed()->find($brand->id));
        $this->assertNotNull(Brand::onlyTrashed()->find($used->id));
        $this->assertSame(1, DB::table('users')->where('id', $userId)->count());
        $this->assertSame(5, (int) $brandActivity->fresh()->state_id);
        $this->assertSame(5, (int) $userActivity->fresh()->state_id);
        $this->assertSame(2, (int) $usedActivity->fresh()->state_id);
        // Only the brand was really deleted, so it is the only removal recorded
        $this->assertSame(
            [$brandActivity->id],
            SupplierActivity::where('action_type', 'delete_trash')->pluck('entity_id')->map(fn ($id) => (int) $id)->all()
        );
    }

    public function test_emptying_the_trash_removes_records_that_depend_on_each_other(): void
    {
        $this->allowTrash();
        $this->createModuleTables();
        [$vehicle, [$deletedBefore, $hidden]] = $this->makeVehicleWithAgreements();
        Agreement::deleteAgreement($deletedBefore);
        $agreementActivity = $this->makeActivity($deletedBefore, 'delete_agreement', 'agreements');
        // Newer, so it is processed first, while the agreement still blocks it
        $vehicleActivity = $this->trashVehicle($vehicle);

        $this->deleteJson('/api/activities/trash/empty')
            ->assertOk()
            ->assertJsonPath('data.removed', 2)
            ->assertJsonPath('data.kept', 0);

        $this->assertNull(Vehicle::withTrashed()->find($vehicle->id));
        $this->assertSame(0, Agreement::withTrashed()->whereIn('id', [$deletedBefore, $hidden])->count());
        $this->assertSame(5, (int) $agreementActivity->fresh()->state_id);
        $this->assertSame(5, (int) $vehicleActivity->fresh()->state_id);
    }

    public function test_entries_of_records_removed_along_with_another_are_closed_too(): void
    {
        $this->allowTrash();
        $this->createModuleTables();
        $brand = $this->makeBrand();
        $model = $this->makeModel($brand, 'V40');
        $model->delete();
        $modelActivity = $this->makeActivity($model->id, 'delete_model', 'models');
        $brand->delete();
        $this->makeActivity($brand->id);

        $this->deleteJson('/api/activities/trash/empty')
            ->assertOk()
            ->assertJsonPath('data.removed', 2);

        $this->assertSame(5, (int) $modelActivity->fresh()->state_id);
        $this->assertSame(2, SupplierActivity::where('action_type', 'delete_trash')->count());
    }

    public function test_a_supplier_only_empties_its_own_trash(): void
    {
        $this->allowAll();
        $this->createModuleTables();
        $brand = $this->makeBrand();
        $brand->delete();
        $activity = $this->makeActivity($brand->id);
        $activity->update(['supplier_id' => 5]);

        $this->actingAsRole('Supplier');
        $supplier = new \App\Models\Supplier();
        $supplier->id = 6;
        auth()->user()->setRelation('supplier', $supplier);

        $this->deleteJson('/api/activities/trash/empty')
            ->assertOk()
            ->assertJsonPath('data.removed', 0)
            ->assertJsonPath('data.kept', 0);

        $this->assertNotNull(Brand::onlyTrashed()->find($brand->id));
        $this->assertSame(2, (int) $activity->fresh()->state_id);
    }

    public function test_trash_listing_uses_the_authenticated_supplier_scope(): void
    {
        $this->allowAll();
        $this->createModuleTables();
        Schema::table('suppliers', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('boss_id')->nullable();
        });
        Cache::put('suppliers.active', collect());
        Cache::put('users.active_administrators', collect());
        Cache::put('suppliers.active_users.5.5', collect());
        Cache::put('suppliers.active_users.5.6', collect());

        $adminBrand = $this->makeBrand();
        $adminBrand->delete();
        $adminActivity = $this->makeActivity($adminBrand->id);
        $supplierBrand = $this->makeBrand();
        $supplierBrand->delete();
        $supplierActivity = $this->makeActivity($supplierBrand->id);
        $supplierActivity->update(['supplier_id' => 5]);
        $otherBrand = $this->makeBrand();
        $otherBrand->delete();
        $otherActivity = $this->makeActivity($otherBrand->id);
        $otherActivity->update(['supplier_id' => 7]);

        foreach (['Administrator', 'SuperAdmin'] as $role) {
            $this->actingAsRole($role);
            $this->getJson('/api/activities?action=delete&state_id=2&supplier_id=5')
                ->assertOk()
                ->assertJsonPath('data.activitiesTotalCount', 1)
                ->assertJsonPath('data.activities.data.0.id', $adminActivity->id);
        }

        $this->getJson('/api/activities?supplier_id=5')
            ->assertOk()
            ->assertJsonPath('data.activitiesTotalCount', 1)
            ->assertJsonPath('data.activities.data.0.id', $supplierActivity->id);

        foreach (['Supplier' => 5, 'User' => 6] as $role => $id) {
            $this->actingAsRole($role);
            $supplier = new \App\Models\Supplier();
            $supplier->id = $id;
            $supplier->boss_id = 5;
            auth()->user()->setRelation('supplier', $supplier);

            $this->getJson('/api/activities?action=delete&state_id=2&supplier_id=7')
                ->assertOk()
                ->assertJsonPath('data.activitiesTotalCount', 1)
                ->assertJsonPath('data.activities.data.0.id', $supplierActivity->id);
        }
    }

    public function test_administrators_cannot_manage_or_empty_supplier_trash(): void
    {
        $this->allowTrash();
        $this->createModuleTables();
        $adminBrand = $this->makeBrand();
        $adminBrand->delete();
        $adminActivity = $this->makeActivity($adminBrand->id);
        $supplierBrand = $this->makeBrand();
        $supplierBrand->delete();
        $supplierActivity = $this->makeActivity($supplierBrand->id);
        $supplierActivity->update(['supplier_id' => 5]);

        foreach (['Administrator', 'SuperAdmin'] as $role) {
            $this->actingAsRole($role);
            $this->deleteJson("/api/activities/{$supplierActivity->id}")->assertNotFound();
            $this->postJson("/api/activities/trash/restore/{$supplierActivity->id}")->assertNotFound();
        }

        $this->deleteJson('/api/activities/trash/empty')
            ->assertOk()
            ->assertJsonPath('data.removed', 1)
            ->assertJsonPath('data.kept', 0);

        $this->assertNull(Brand::withTrashed()->find($adminBrand->id));
        $this->assertNotNull(Brand::onlyTrashed()->find($supplierBrand->id));
        $this->assertSame(5, (int) $adminActivity->fresh()->state_id);
        $this->assertSame(2, (int) $supplierActivity->fresh()->state_id);
    }

    // Moves the record and its entry to the past
    private function age(\Illuminate\Database\Eloquent\Model $record, int $days): void
    {
        $record->newQueryWithoutScopes()->whereKey($record->getKey())->update(['deleted_at' => now()->subDays($days)]);
    }

    // Scheduled commands run without a logged in user
    private function logOut(): void
    {
        auth()->guard('api')->forgetUser();
    }

    public function test_the_scheduled_cleanup_only_removes_expired_records_without_a_user(): void
    {
        $this->createModuleTables();
        $expired = $this->makeBrand();
        $expired->delete();
        $this->age($expired, 30);
        $expiredActivity = $this->makeActivity($expired->id);
        $expiredActivity->update(['supplier_id' => 5]);

        $recent = $this->makeBrand();
        $recent->delete();
        $this->age($recent, 29);
        $recentActivity = $this->makeActivity($recent->id);
        // An old entry doesn't make a recently deleted record expire
        $recentActivity->forceFill(['created_at' => now()->subDays(90)])->save();

        $userId = DB::table('users')->insertGetId(['deleted_at' => now()->subDays(60)]);
        $userActivity = $this->makeActivity($userId, 'delete_user', 'users_admin');
        // Empty metadata is stored as a list instead of an object
        $expiredActivity->update(['metadata' => '[]']);
        $this->logOut();

        $this->artisan('trash:purge-expired')->assertSuccessful();

        $this->assertNull(Brand::withTrashed()->find($expired->id));
        $this->assertNotNull(Brand::onlyTrashed()->find($recent->id));
        $this->assertSame(1, DB::table('users')->where('id', $userId)->count());
        $this->assertSame(5, (int) $expiredActivity->fresh()->state_id);
        $this->assertSame(5, (int) $userActivity->fresh()->state_id);
        $this->assertSame(2, (int) $recentActivity->fresh()->state_id);

        // Only the real deletion is recorded, without a user and visible to its owner
        $removal = SupplierActivity::where('action_type', 'delete_trash')->sole();
        $this->assertNull($removal->user_id);
        $this->assertSame(5, (int) $removal->supplier_id);
        $this->assertSame($expiredActivity->id, (int) $removal->entity_id);
    }

    public function test_the_cleanup_preview_and_invalid_options_change_nothing(): void
    {
        $this->createModuleTables();
        $brand = $this->makeBrand();
        $brand->delete();
        $this->age($brand, 40);
        $activity = $this->makeActivity($brand->id);
        $this->logOut();

        $this->artisan('trash:purge-expired --dry-run')->assertSuccessful();

        foreach (['0', '-5', 'abc'] as $days) {
            $this->artisan("trash:purge-expired --days={$days}")->assertFailed();
        }

        $this->assertNotNull(Brand::onlyTrashed()->find($brand->id));
        $this->assertSame(2, (int) $activity->fresh()->state_id);
        $this->assertSame(1, SupplierActivity::count());
    }

    public function test_soft_delete_keeps_the_file_and_purging_removes_it(): void
    {
        $this->allowTrash();
        $brand = $this->makeBrand();
        Brand::deleteBrand($brand->id);
        $activity = $this->makeActivity($brand->id);

        Storage::disk('public')->assertExists('brands/logo.png');

        $this->deleteJson("/api/activities/{$activity->id}")->assertOk();

        $this->assertNull(Brand::withTrashed()->find($brand->id));
        Storage::disk('public')->assertMissing('brands/logo.png');
    }
}

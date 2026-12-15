<?php

namespace Tests\Feature;

use App\Http\Controllers\AgreementController;
use App\Http\Controllers\PayoutController;
use App\Http\Requests\AgreementRequest;
use App\Http\Requests\VehicleRequest;
use App\Models\Agreement;
use App\Models\Payout;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleClient;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Routing\Route;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PayoutPurchaseAgreementTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');

        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('boss_id')->nullable();
            $table->softDeletes();
        });
        Schema::create('payout_states', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('payouts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->unsignedBigInteger('payout_state_id');
            $table->string('message')->default('ABC123');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('agreements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('payout_id')->nullable();
            $table->unsignedBigInteger('agreement_type_id');
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->unsignedBigInteger('vehicle_client_id')->nullable();
            $table->string('agreement_id');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('vehicles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->unsignedBigInteger('payout_id')->nullable();
            $table->unsignedBigInteger('agreement_purchase_id')->nullable();
            $table->integer('state_id')->default(10);
            $table->string('reg_num');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('vehicle_clients', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('vehicle_id');
            $table->timestamps();
        });
        Schema::create('supplier_activities', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->unsignedBigInteger('entity_id');
            foreach (['entity_type', 'action_type', 'title', 'description', 'icon', 'route', 'metadata'] as $field) {
                $table->text($field)->nullable();
            }
            $table->timestamps();
        });

        $user = new User;
        $user->id = 1;
        $user->setRelation('roles', collect([new Role(['name' => 'Supplier'])]));
        $user->setRelation('supplier', (new Supplier)->forceFill(['id' => 7]));
        $this->actingAs($user);
    }

    public function test_payout_list_shows_linked_purchases_and_keeps_unlinked_payments_separate(): void
    {
        $paid = Payout::create(['supplier_id' => 7, 'payout_state_id' => 4]);
        $unlinked = Payout::create(['supplier_id' => 7, 'payout_state_id' => 4]);
        Payout::create(['supplier_id' => 8, 'payout_state_id' => 4]);
        $agreement = new Agreement(['agreement_type_id' => 2, 'agreement_id' => '123']);
        $agreement->payout()->associate($paid)->save();

        $request = Request::create('/api/payouts', 'GET', ['supplier_id' => 8]);
        $response = (new PayoutController)->index($request);
        $this->assertSame(200, $response->getStatusCode());

        $payouts = collect($response->getData(true)['data']['payouts']['data'])->keyBy('id');
        $this->assertCount(2, $payouts);
        $this->assertTrue($payouts[$paid->id]['has_purchase_agreement']);
        $this->assertSame('123', $payouts[$paid->id]['purchase_agreement']['agreement_id']);
        $this->assertFalse($payouts[$unlinked->id]['has_purchase_agreement']);
        $this->assertNull($payouts[$unlinked->id]['purchase_agreement']);

        $agreement->delete();
        $archived = collect((new PayoutController)->index($request)->getData(true)['data']['payouts']['data'])->keyBy('id');
        $this->assertTrue($archived[$paid->id]['has_purchase_agreement']);
        $this->assertNull($archived[$paid->id]['purchase_agreement']);
    }

    public function test_payout_cannot_be_reused_or_linked_across_suppliers_or_before_settlement(): void
    {
        $paid = Payout::create(['supplier_id' => 7, 'payout_state_id' => 4]);
        $pending = Payout::create(['supplier_id' => 7, 'payout_state_id' => 1]);
        $otherSupplier = Payout::create(['supplier_id' => 8, 'payout_state_id' => 4]);
        Agreement::create([
            'payout_id' => $paid->id,
            'agreement_type_id' => 2,
            'agreement_id' => '123',
            'deleted_at' => now(),
        ]);

        foreach ([[$paid, 2, 409], [$pending, 2, 422], [$otherSupplier, 2, 422], [$paid, 1, 422]] as [$payout, $type, $status]) {
            $request = AgreementRequest::create('/api/agreements', 'POST', [
                'payout_id' => $payout->id,
                'agreement_type_id' => $type,
            ]);
            $request->setUserResolver(fn () => auth()->user());

            $response = (new AgreementController)->store($request);

            $this->assertSame($status, $response->getStatusCode());
            $this->assertFalse($response->getData(true)['success']);
        }
    }

    private function existingPurchase(?int $supplierId = 7): array
    {
        $vehicle = Vehicle::create(['supplier_id' => $supplierId, 'reg_num' => 'ABC123', 'state_id' => 10]);
        $client = VehicleClient::create(['vehicle_id' => $vehicle->id]);
        $agreement = Agreement::create([
            'supplier_id' => $supplierId, 'vehicle_client_id' => $client->id,
            'agreement_type_id' => 2, 'agreement_id' => '456',
        ]);
        $vehicle->update(['agreement_purchase_id' => $agreement->id]);

        return [$vehicle, $agreement];
    }

    private function link(Payout $payout, Agreement $agreement)
    {
        $request = Request::create('/api/agreements/'.$agreement->id.'/link-payout', 'POST', ['payout_id' => $payout->id]);
        $request->setUserResolver(fn () => auth()->user());

        return (new AgreementController)->linkPayout($request, $agreement->id);
    }

    private function validatePlate(array $data)
    {
        $request = VehicleRequest::create('/api/vehicles/validateRegNum', 'POST', [
            'reg_num' => 'ABC123', 'agreement_type_id' => 2, ...$data,
        ]);
        $route = (new Route('POST', 'api/vehicles/validateRegNum', []))->name('vehicles.validateRegNum');
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);
        $validator = Validator::make($request->all(), $request->rules(), $request->messages());
        $this->assertTrue($validator->fails());
        try {
            $request->failedValidation($validator);
        } catch (HttpResponseException $exception) {
            return $exception->getResponse();
        }
        $this->fail('Expected an existing vehicle response.');
    }

    public function test_existing_stock_purchase_is_offered_only_from_payout_without_creating_or_linking_records(): void
    {
        [$vehicle, $agreement] = $this->existingPurchase();
        $payout = Payout::create(['supplier_id' => 7, 'payout_state_id' => 4]);

        $ordinary = $this->validatePlate([]);
        $this->assertNull($ordinary->getData(true)['purchase_agreement']);
        $response = $this->validatePlate(['payout_id' => $payout->id]);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame($agreement->id, $response->getData(true)['purchase_agreement']['id']);
        $this->assertNull($agreement->fresh()->payout_id);
        $this->assertNull($vehicle->fresh()->payout_id);
        $this->assertDatabaseCount('agreements', 1);
        $this->assertDatabaseCount('vehicles', 1);
    }

    public function test_accepting_links_the_payment_to_existing_purchase_and_vehicle_without_duplicates(): void
    {
        [$vehicle, $agreement] = $this->existingPurchase();
        $payout = Payout::create(['supplier_id' => 7, 'payout_state_id' => 4]);

        $response = $this->link($payout, $agreement);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($payout->id, $agreement->fresh()->payout_id);
        $this->assertSame($payout->id, $vehicle->fresh()->payout_id);
        $this->assertDatabaseCount('agreements', 1);
        $this->assertDatabaseCount('vehicles', 1);
        $this->assertDatabaseHas('supplier_activities', ['entity_id' => $agreement->id, 'action_type' => 'update_agreement']);
        $this->assertSame(409, $this->link($payout, $agreement)->getStatusCode());
    }

    public function test_linking_rejects_foreign_unpaid_or_mismatched_payments_and_unavailable_agreements(): void
    {
        [$vehicle, $agreement] = $this->existingPurchase();
        foreach ([
            ['supplier_id' => 8, 'payout_state_id' => 4],
            ['supplier_id' => 7, 'payout_state_id' => 1],
            ['supplier_id' => 7, 'payout_state_id' => 4, 'message' => 'XYZ999'],
        ] as $data) {
            $payout = Payout::create($data);
            $this->assertSame(422, $this->link($payout, $agreement)->getStatusCode());
        }

        $paid = Payout::create(['supplier_id' => 7, 'payout_state_id' => 4]);
        $vehicle->update(['state_id' => 12]);
        $this->assertSame(422, $this->link($paid, $agreement)->getStatusCode());
        $vehicle->update(['state_id' => 10]);
        $agreement->update(['agreement_type_id' => 1]);
        $this->assertSame(404, $this->link($paid, $agreement)->getStatusCode());
        $agreement->update(['agreement_type_id' => 2, 'supplier_id' => 8]);
        $this->assertSame(404, $this->link($paid, $agreement)->getStatusCode());
        $agreement->update(['supplier_id' => 7]);
        $agreement->delete();
        $this->assertSame(404, $this->link($paid, $agreement)->getStatusCode());
        $this->assertNull($vehicle->fresh()->payout_id);
    }

    public function test_linking_never_overwrites_an_existing_payment_on_the_agreement_or_vehicle(): void
    {
        [$vehicle, $agreement] = $this->existingPurchase();
        $paid = Payout::create(['supplier_id' => 7, 'payout_state_id' => 4]);
        $other = Payout::create(['supplier_id' => 7, 'payout_state_id' => 4]);
        $agreement->update(['payout_id' => $other->id]);
        $this->assertSame(409, $this->link($paid, $agreement)->getStatusCode());
        $this->assertSame($other->id, $agreement->fresh()->payout_id);
        $agreement->update(['payout_id' => null]);
        $vehicle->update(['payout_id' => $other->id]);
        $this->assertSame(409, $this->link($paid, $agreement)->getStatusCode());
        $this->assertNull($agreement->fresh()->payout_id);
        $this->assertSame($other->id, $vehicle->fresh()->payout_id);
    }

    public function test_vehicle_without_purchase_keeps_existing_selection_behavior_and_sold_vehicles_are_not_offered(): void
    {
        [$vehicle, $agreement] = $this->existingPurchase();
        $vehicle->update(['agreement_purchase_id' => null]);
        $response = $this->validatePlate(['payout_id' => 1]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($vehicle->id, $response->getData(true)['vehicle_id']);

        $vehicle->update(['agreement_purchase_id' => $agreement->id, 'state_id' => 12]);
        $response = $this->validatePlate(['payout_id' => 1]);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertNull($response->getData(true)['purchase_agreement']);
    }

    public function test_team_users_link_within_their_boss_scope_and_admins_only_within_the_administrative_scope(): void
    {
        [, $agreement] = $this->existingPurchase();
        $paid = Payout::create(['supplier_id' => 7, 'payout_state_id' => 4]);
        auth()->user()->setRelation('roles', collect([new Role(['name' => 'User'])]));
        auth()->user()->setRelation('supplier', (new Supplier)->forceFill(['boss_id' => 7]));
        $this->assertSame(200, $this->link($paid, $agreement)->getStatusCode());

        auth()->user()->setRelation('roles', collect([new Role(['name' => 'Administrator'])]));
        $foreign = Payout::create(['supplier_id' => 7, 'payout_state_id' => 4]);
        $this->assertSame(422, $this->link($foreign, $agreement)->getStatusCode());
        [, $adminAgreement] = $this->existingPurchase(null);
        $adminPaid = Payout::create(['supplier_id' => null, 'payout_state_id' => 4]);
        $this->assertSame(200, $this->link($adminPaid, $adminAgreement)->getStatusCode());
    }
}

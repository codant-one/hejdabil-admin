<?php

namespace Tests\Feature;

use App\Http\Controllers\AgreementController;
use App\Http\Controllers\PayoutController;
use App\Http\Requests\AgreementRequest;
use App\Models\Agreement;
use App\Models\Payout;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('payout_state_id');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('agreements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('payout_id')->nullable();
            $table->unsignedBigInteger('agreement_type_id');
            $table->string('agreement_id');
            $table->timestamps();
            $table->softDeletes();
        });

        $user = new User;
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
}

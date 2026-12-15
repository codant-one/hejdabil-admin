<?php

namespace Tests\Feature;

use App\Http\Controllers\AgreementController;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AgreementClientListingTest extends TestCase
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

        Schema::create('agreements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->unsignedBigInteger('vehicle_client_id')->nullable();
            $table->softDeletes();
        });
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('boss_id')->nullable();
            $table->softDeletes();
        });
        Schema::create('clients', function (Blueprint $table) {
            $table->id();
            $table->string('fullname');
            $table->softDeletes();
        });
        Schema::create('agreement_clients', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agreement_id');
            $table->unsignedBigInteger('client_id')->nullable();
            $table->string('fullname')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
        });
        Schema::create('vehicle_clients', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('vehicle_id')->nullable();
            $table->unsignedBigInteger('client_id')->nullable();
            $table->string('fullname')->nullable();
            $table->string('email')->nullable();
        });
        Schema::create('tokens', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agreement_id');
            $table->string('signing_token')->nullable();
            $table->string('recipient_email')->nullable();
            $table->string('signature_status')->nullable();
            $table->timestamp('token_expires_at')->nullable();
        });

        DB::table('clients')->insert([
            ['id' => 1, 'fullname' => 'First'],
            ['id' => 2, 'fullname' => 'Second'],
        ]);
        DB::table('vehicle_clients')->insert([
            ['id' => 1, 'client_id' => 1],
            ['id' => 2, 'client_id' => 2],
        ]);
        DB::table('agreements')->insert([
            ['id' => 1, 'supplier_id' => 7, 'vehicle_client_id' => null],
            ['id' => 2, 'supplier_id' => 7, 'vehicle_client_id' => 1],
            ['id' => 3, 'supplier_id' => 7, 'vehicle_client_id' => 2],
            ['id' => 4, 'supplier_id' => 8, 'vehicle_client_id' => null],
            ['id' => 5, 'supplier_id' => 7, 'vehicle_client_id' => null],
        ]);
        DB::table('agreements')->where('id', 5)->update(['deleted_at' => now()]);
        DB::table('agreement_clients')->insert([
            ['id' => 1, 'agreement_id' => 1, 'client_id' => 1],
            ['id' => 2, 'agreement_id' => 4, 'client_id' => 1],
            ['id' => 3, 'agreement_id' => 5, 'client_id' => 1],
        ]);

        Cache::put('suppliers.active', collect(), 300);
        Cache::put('agreement_types.all', collect(), 300);

        $user = new User;
        $user->setRelation('roles', collect([new Role(['name' => 'Supplier'])]));
        $user->setRelation('supplier', (new Supplier)->forceFill(['id' => 7]));
        $this->actingAs($user);
    }

    public function test_client_filter_applies_before_pagination_and_keeps_supplier_scope(): void
    {
        foreach ([1 => 2, 2 => 1] as $page => $expectedId) {
            $request = Request::create('/api/agreements', 'GET', [
                'client_id' => 1,
                'orderByField' => 'id',
                'orderBy' => 'desc',
                'limit' => 1,
                'page' => $page,
            ]);
            app()->instance('request', $request);
            $response = (new AgreementController)->index($request);

            $this->assertSame(200, $response->getStatusCode(), $response->getContent());
            $data = $response->getData(true)['data'];
            $this->assertSame(2, $data['agreementsTotalCount']);
            $this->assertSame($expectedId, $data['agreements']['data'][0]['id']);
        }
    }

    public function test_listing_without_client_filter_remains_unchanged(): void
    {
        $response = (new AgreementController)->index(Request::create('/api/agreements', 'GET', [
            'orderByField' => 'id',
            'orderBy' => 'desc',
        ]));

        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $data = $response->getData(true)['data'];
        $this->assertSame(3, $data['agreementsTotalCount']);
        $this->assertSame([3, 2, 1], array_column($data['agreements']['data'], 'id'));
    }

    public function test_filter_returns_no_contracts_for_an_unrelated_client(): void
    {
        $response = (new AgreementController)->index(Request::create('/api/agreements', 'GET', [
            'client_id' => 999,
        ]));

        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $data = $response->getData(true)['data'];
        $this->assertSame(0, $data['agreementsTotalCount']);
        $this->assertSame([], $data['agreements']['data']);
    }
}

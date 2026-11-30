<?php

namespace Tests\Feature;

use App\Http\Controllers\UsersController;
use App\Models\SupplierActivity;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminUserDeletionTest extends TestCase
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

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('email');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });

        Schema::create('user_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
        });
    }

    protected function tearDown(): void
    {
        DB::disconnect('sqlite');
        parent::tearDown();
    }

    private function makeUser(string $email, string $role): User
    {
        $user = User::forceCreate(['email' => $email]);
        $roleId = DB::table('roles')->where('name', $role)->value('id')
            ?? DB::table('roles')->insertGetId(['name' => $role, 'guard_name' => 'api']);

        DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => User::class, 'model_id' => $user->id]);

        return $user;
    }

    private function findInactive(string $email): ?array
    {
        $response = (new UsersController())->inactiveUser(new Request(['email' => $email]));

        return $response->getData(true)['data']['inactive_user'];
    }

    public function test_only_non_deleted_administrators_are_listed(): void
    {
        $kept = $this->makeUser('kept@example.com', 'Administrator');
        $this->makeUser('deleted@example.com', 'Administrator')->delete();

        $response = (new UsersController())->index(new Request());

        $this->assertSame([$kept->id], array_column($response->getData(true)['data']['users']['data'], 'id'));
    }

    public function test_only_a_deleted_administrator_is_offered_for_reactivation(): void
    {
        $this->makeUser('active@example.com', 'Administrator');
        $this->makeUser('supplier@example.com', 'Supplier')->delete();
        $deleted = $this->makeUser('deleted@example.com', 'SuperAdmin');
        $deleted->delete();

        $this->assertNull($this->findInactive('active@example.com'));
        $this->assertNull($this->findInactive('supplier@example.com'));
        $this->assertSame($deleted->id, $this->findInactive('deleted@example.com')['id']);
    }
}

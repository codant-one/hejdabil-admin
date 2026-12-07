<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Plan;
use App\Models\Supplier;
use App\Models\SupplierActivity;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TrashRestoreStateTest extends TestCase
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

        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('boss_id')->nullable();
            $table->unsignedBigInteger('state_id')->default(2);
            $table->timestamps();
            $table->softDeletes();
        });

        foreach (['clients', 'plans'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('state_id')->default(2);
                $table->timestamps();
                $table->softDeletes();
            });
        }

        Schema::create('supplier_activities', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('state_id')->default(2);
            $table->unsignedBigInteger('entity_id');
            $table->string('entity_type');
            $table->string('action_type');
            $table->text('metadata')->nullable();
            $table->timestamps();
        });

        // Needed to resolve the user relation while deleting and restoring suppliers
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->softDeletes();
        });
    }

    protected function tearDown(): void
    {
        DB::disconnect('sqlite');
        parent::tearDown();
    }

    private function makeSupplier(?int $bossId = null): Supplier
    {
        return Supplier::forceCreate(['boss_id' => $bossId, 'state_id' => 2]);
    }

    // Same round trip the metadata goes through when stored in the activity
    private function storedMetadata(array $values): object
    {
        return json_decode(json_encode($values));
    }

    public function test_restoring_a_supplier_keeps_members_deleted_earlier_in_the_trash(): void
    {
        $boss = $this->makeSupplier();
        $deletedBefore = $this->makeSupplier($boss->id);
        $member = $this->makeSupplier($boss->id);
        Supplier::deleteSupplier($deletedBefore->id);

        $metadata = $this->storedMetadata(['branch_states' => Supplier::branchStates($boss->id)]);
        Supplier::deleteSupplier($boss->id);
        $this->assertNull(Supplier::find($member->id));

        Supplier::onlyTrashed()->findOrFail($boss->id)->restore();
        Supplier::restoreItem($boss->id, $metadata);

        $this->assertSame(2, (int) Supplier::findOrFail($boss->id)->state_id);
        $this->assertSame(2, (int) Supplier::findOrFail($member->id)->state_id);
        $this->assertNotNull(Supplier::onlyTrashed()->find($deletedBefore->id));
    }

    public function test_activating_a_supplier_outside_the_trash_uses_the_delete_activity(): void
    {
        $boss = $this->makeSupplier();
        $deletedBefore = $this->makeSupplier($boss->id);
        Supplier::deleteSupplier($deletedBefore->id);

        $activity = SupplierActivity::create([
            'entity_id' => $boss->id,
            'entity_type' => 'suppliers',
            'action_type' => 'delete_supplier',
            'metadata' => json_encode(['branch_states' => Supplier::branchStates($boss->id)]),
        ]);
        Supplier::deleteSupplier($boss->id);

        Supplier::activateSupplier($boss->id);

        $this->assertNotNull(Supplier::find($boss->id));
        $this->assertNotNull(Supplier::onlyTrashed()->find($deletedBefore->id));
        // Closed, so a later activation can't reuse outdated information
        $this->assertSame(1, (int) $activity->fresh()->state_id);
    }

    public function test_restoring_a_client_brings_back_its_previous_state(): void
    {
        $client = Client::forceCreate(['state_id' => 2]);
        Client::deleteClient($client->id);
        Client::onlyTrashed()->findOrFail($client->id)->restore();

        Client::restoreItem($client->id, $this->storedMetadata(['previous_state_id' => 2]));

        $this->assertSame(2, (int) Client::findOrFail($client->id)->state_id);
    }

    public function test_deleting_a_plan_does_not_deactivate_it(): void
    {
        $plan = Plan::forceCreate(['state_id' => 2]);

        Plan::deletePlan($plan->id);

        $this->assertNull(Plan::find($plan->id));
        $this->assertSame(2, (int) Plan::onlyTrashed()->findOrFail($plan->id)->state_id);
    }

    public function test_restoring_a_plan_deleted_as_inactive_brings_back_its_previous_state(): void
    {
        // How deletions used to leave a plan
        $plan = Plan::forceCreate(['state_id' => 1]);
        $plan->delete();
        Plan::onlyTrashed()->findOrFail($plan->id)->restore();

        Plan::restoreItem($plan->id, $this->storedMetadata(['old_values' => ['state_id' => 2]]));

        $this->assertSame(2, (int) Plan::findOrFail($plan->id)->state_id);
    }
}

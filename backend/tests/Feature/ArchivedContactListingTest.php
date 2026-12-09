<?php

namespace Tests\Feature;

use App\Http\Controllers\ArchivedContactController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ArchivedContactListingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');

        Schema::create('archived_contacts', function (Blueprint $table) {
            $table->id();
            $table->string('full_name');
        });
        Schema::create('archived_contact_files', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('archived_contact_id');
            $table->string('type');
            $table->string('name');
        });

        DB::table('archived_contacts')->insert([
            ['id' => 1, 'full_name' => 'First'],
            ['id' => 2, 'full_name' => 'Second'],
        ]);
        DB::table('archived_contact_files')->insert([
            ['id' => 1, 'archived_contact_id' => 1, 'type' => 'documents', 'name' => 'First document'],
            ['id' => 2, 'archived_contact_id' => 1, 'type' => 'invoices', 'name' => 'Invoice'],
            ['id' => 3, 'archived_contact_id' => 1, 'type' => 'documents', 'name' => 'Second document'],
        ]);
    }

    public function test_listing_preserves_files_and_groups_them_by_type(): void
    {
        foreach ([1, 10, -1] as $limit) {
            $response = (new ArchivedContactController)->index(Request::create('/', 'GET', ['limit' => $limit]));

            $this->assertSame(200, $response->getStatusCode());
            $data = $response->getData();
            $this->assertSame(2, $data->data->contactsTotalCount);
            $this->assertCount($limit === 1 ? 1 : 2, $data->data->contacts->data);

            $first = $data->data->contacts->data[0];
            $this->assertSame(3, $first->files_count);
            $this->assertCount(3, $first->files);
            $this->assertEquals([$first->files[0], $first->files[2]], $first->files_by_type->documents);
            $this->assertEquals([$first->files[1]], $first->files_by_type->invoices);

            if ($limit !== 1) {
                $second = $data->data->contacts->data[1];
                $this->assertSame(0, $second->files_count);
                $this->assertSame([], $second->files);
                $this->assertEquals((object) [], $second->files_by_type);
            }
        }
    }
}

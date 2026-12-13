<?php

namespace Tests\Feature;

use App\Http\Controllers\ArchivedContactController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

class ArchivedContactListingTest extends TestCase
{
    private ?string $storageRoot = null;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');

        Schema::create('states', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('payout_states', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        DB::table('states')->insert([
            ['id' => 4, 'name' => 'Obetald'],
            ['id' => 7, 'name' => 'Betald'],
        ]);
        DB::table('payout_states')->insert(['id' => 4, 'name' => 'Slutförd']);

        Schema::create('archived_contacts', function (Blueprint $table) {
            $table->id();
            $table->string('full_name');
        });
        Schema::create('archived_contact_files', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('archived_contact_id');
            $table->string('type');
            $table->string('name');
            $table->string('file')->nullable();
            $table->unsignedBigInteger('state_id')->nullable();
            $table->unsignedBigInteger('payout_state_id')->nullable();
            $table->string('signature_status')->nullable();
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

    protected function tearDown(): void
    {
        if ($this->storageRoot !== null) {
            File::deleteDirectory($this->storageRoot);
        }
        parent::tearDown();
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

    public function test_sizes_match_the_actual_downloaded_zip_for_each_module(): void
    {
        $this->storageRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'archive-sizes-'.Str::uuid();
        $this->app->useStoragePath($this->storageRoot);
        File::ensureDirectoryExists(storage_path('app/public/first'));
        File::ensureDirectoryExists(storage_path('app/public/second'));

        DB::table('archived_contact_files')->insert([
            ['id' => 4, 'archived_contact_id' => 1, 'type' => 'billings', 'name' => 'Billing'],
            ['id' => 5, 'archived_contact_id' => 1, 'type' => 'agreements', 'name' => 'Agreement'],
            ['id' => 6, 'archived_contact_id' => 1, 'type' => 'payouts', 'name' => 'Payout'],
        ]);

        $originalSizes = [];
        foreach (range(1, 6) as $id) {
            $path = ($id === 3 ? 'second' : 'first').'/'.($id === 3 ? 1 : $id).'.pdf';
            $contents = str_repeat("PDF test content {$id}\n", 1000 * $id);
            File::put(storage_path('app/public/'.$path), $contents);
            DB::table('archived_contact_files')->where('id', $id)->update(['file' => $path]);
            $originalSizes[$id] = strlen($contents);
        }

        $controller = new ArchivedContactController;
        $response = $controller->index(Request::create('/', 'GET', ['limit' => -1]));
        $this->assertSame(200, $response->getStatusCode());
        $contact = $response->getData()->data->contacts->data[0];
        $this->assertSame([], File::files(storage_path('app/tmp')));

        foreach ($contact->files as $file) {
            $this->assertSame($originalSizes[$file->id], $file->size_bytes);
        }

        foreach (['documents', 'invoices', 'billings', 'agreements', 'payouts'] as $type) {
            $download = $controller->downloadZip(Request::create('/', 'POST', ['id' => 1, 'type' => $type]));
            $this->assertSame(200, $download->getStatusCode());
            $zipPath = $download->getFile()->getPathname();
            $this->assertSame(filesize($zipPath), $contact->zip_sizes_by_type->{$type});
            $this->assertLessThan(
                array_sum(array_map(fn ($file) => $file->size_bytes, $contact->files_by_type->{$type})),
                $contact->zip_sizes_by_type->{$type}
            );

            if ($type === 'documents') {
                $zip = new ZipArchive;
                $this->assertTrue($zip->open($zipPath));
                $this->assertSame(2, $zip->numFiles);
                $this->assertNotFalse($zip->locateName('1.pdf'));
                $this->assertNotFalse($zip->locateName('3_1.pdf'));
                $zip->close();
            }
            File::delete($zipPath);
        }

        $download = $controller->downloadZip(Request::create('/', 'POST', ['id' => 1]));
        $this->assertSame(200, $download->getStatusCode());
        $zipPath = $download->getFile()->getPathname();
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($zipPath));
        $this->assertSame(6, $zip->numFiles);
        $zip->close();
        File::delete($zipPath);

        $files = $controller->files(Request::create('/', 'GET', ['id' => 1, 'file_type' => 'documents', 'limit' => 1]));
        $this->assertSame(200, $files->getStatusCode());
        $this->assertSame($originalSizes[1], $files->getData()->data->files->data[0]->size_bytes);
    }

    public function test_unavailable_files_have_unknown_sizes_and_no_downloadable_zip(): void
    {
        $controller = new ArchivedContactController;
        $response = $controller->index(Request::create('/', 'GET', ['limit' => -1]));
        $this->assertSame(200, $response->getStatusCode());
        $contact = $response->getData()->data->contacts->data[0];
        $this->assertNull($contact->files[0]->size_bytes);
        $this->assertNull($contact->zip_sizes_by_type->documents);

        $download = $controller->downloadZip(Request::create('/', 'POST', ['id' => 1, 'type' => 'documents']));
        $this->assertSame(404, $download->getStatusCode());
    }

    public function test_archive_listing_and_file_listing_include_the_correct_state_relations(): void
    {
        DB::table('archived_contact_files')->where('id', 1)->update(['signature_status' => 'signed']);
        DB::table('archived_contact_files')->where('id', 2)->update(['state_id' => 7]);
        DB::table('archived_contact_files')->insert([
            'id' => 4,
            'archived_contact_id' => 1,
            'type' => 'payouts',
            'name' => 'Payout',
            'state_id' => 4,
            'payout_state_id' => 4,
        ]);

        $controller = new ArchivedContactController();
        $contacts = $controller->index(Request::create('/', 'GET', ['limit' => -1]));
        $this->assertSame(200, $contacts->getStatusCode());
        $files = $contacts->getData()->data->contacts->data[0]->files;
        $this->assertSame('signed', $files[0]->signature_status);
        $this->assertSame('Betald', $files[1]->state->name);
        $this->assertSame('Obetald', $files[3]->state->name);
        $this->assertSame('Slutförd', $files[3]->payout_state->name);

        $response = $controller->files(Request::create('/', 'GET', ['id' => 1, 'limit' => -1]));
        $this->assertSame(200, $response->getStatusCode());
        $files = $response->getData()->data->files->data;
        $this->assertSame('signed', $files[0]->signature_status);
        $this->assertSame('Betald', $files[1]->state->name);
        $this->assertSame('Slutförd', $files[3]->payout_state->name);
    }
}

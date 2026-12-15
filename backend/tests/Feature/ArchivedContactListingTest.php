<?php

namespace Tests\Feature;

use App\Http\Controllers\ArchivedContactController;
use App\Models\SupplierActivity;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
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

        $user = new class {
            public int $id = 42;

            public function getRoleNames()
            {
                return collect(['Admin']);
            }
        };
        Auth::shouldReceive('check')->andReturn(true);
        Auth::shouldReceive('user')->andReturn($user);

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
            $table->string('company');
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
            ['id' => 1, 'full_name' => 'First', 'company' => 'First Company'],
            ['id' => 2, 'full_name' => 'Second', 'company' => 'Second Company'],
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
        $this->assertSame(0, SupplierActivity::count());

        foreach ($contact->files as $file) {
            $this->assertSame($originalSizes[$file->id], $file->size_bytes);
        }

        foreach (['documents', 'invoices', 'billings', 'agreements', 'payouts'] as $type) {
            $download = $controller->downloadZip(Request::create('/', 'POST', ['id' => 1, 'type' => $type]));
            $this->assertSame(200, $download->getStatusCode());
            $activity = SupplierActivity::latest('id')->firstOrFail();
            $this->assertSame(42, $activity->user_id);
            $this->assertNull($activity->supplier_id);
            $this->assertSame(1, $activity->entity_id);
            $this->assertSame('contacts', $activity->entity_type);
            $this->assertSame('download_archived_contact', $activity->action_type);
            $this->assertSame('/dashboard/admin/contacts', $activity->route);
            $this->assertStringContainsString('First Company', $activity->title);
            $metadata = json_decode($activity->metadata, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(1, $metadata['archived_contact_id']);
            $this->assertSame('First Company', $metadata['company']);
            $this->assertSame('First', $metadata['full_name']);
            $this->assertSame($type, $metadata['file_type']);
            $this->assertSame(
                array_map(fn ($file) => $file->id, $contact->files_by_type->{$type}),
                $metadata['file_ids']
            );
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
        $this->assertSame(6, SupplierActivity::count());
        $metadata = json_decode(SupplierActivity::latest('id')->firstOrFail()->metadata, true, 512, JSON_THROW_ON_ERROR);
        $this->assertNull($metadata['file_type']);
        $this->assertSame(range(1, 6), $metadata['file_ids']);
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
        $this->assertSame(0, SupplierActivity::count());
        $download = $controller->downloadZip(Request::create('/', 'POST', ['id' => 2]));
        $this->assertSame(404, $download->getStatusCode());
        $this->assertSame(0, SupplierActivity::count());
    }

    private function prepareDownloadFile(): void
    {
        $this->storageRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'archive-audit-'.Str::uuid();
        $this->app->useStoragePath($this->storageRoot);
        File::ensureDirectoryExists(storage_path('app/public'));
        File::put(storage_path('app/public/test.pdf'), 'Test PDF content');
        DB::table('archived_contact_files')->where('id', 1)->update(['file' => 'test.pdf']);
    }

    public function test_download_activity_only_includes_available_files(): void
    {
        $this->prepareDownloadFile();
        $download = (new ArchivedContactController)->downloadZip(Request::create('/', 'POST', ['id' => 1, 'type' => 'documents']));

        $this->assertSame(200, $download->getStatusCode());
        $this->assertSame(1, SupplierActivity::count());
        $metadata = json_decode(SupplierActivity::firstOrFail()->metadata, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([1], $metadata['file_ids']);
        $this->assertSame('documents', $metadata['file_type']);
        File::delete($download->getFile()->getPathname());
    }

    public function test_failed_activity_write_removes_the_zip_and_does_not_return_a_download(): void
    {
        $this->prepareDownloadFile();
        DB::unprepared("CREATE TRIGGER fail_download_activity BEFORE INSERT ON supplier_activities
            BEGIN SELECT RAISE(FAIL, 'activity failure'); END");

        $download = (new ArchivedContactController)->downloadZip(Request::create('/', 'POST', ['id' => 1]));

        $this->assertSame(500, $download->getStatusCode());
        $this->assertFalse($download->getData()->success);
        $this->assertSame(0, SupplierActivity::count());
        $this->assertSame([], File::files(storage_path('app/tmp')));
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

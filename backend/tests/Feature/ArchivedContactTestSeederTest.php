<?php

namespace Tests\Feature;

use App\Models\ArchivedContact;
use Carbon\Carbon;
use Database\Seeders\ArchivedContactTestSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use setasign\Fpdi\Fpdi;
use Tests\TestCase;

class ArchivedContactTestSeederTest extends TestCase
{
    private string $diskRoot;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');

        Schema::create('plans', function (Blueprint $table) {
            $table->id();
        });
        Schema::create('states', function (Blueprint $table) {
            $table->id();
            $table->string('label');
        });
        Schema::create('payout_states', function (Blueprint $table) {
            $table->id();
            $table->string('label');
        });
        Schema::create('archived_contacts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('original_user_id');
            $table->foreignId('plan_id')->constrained('plans');
            $table->unsignedBigInteger('avatar_id');
            $table->string('full_name');
            $table->string('email');
            $table->string('avatar');
            $table->string('company');
            $table->string('organization_number');
            $table->timestamp('account_created_at');
            $table->timestamp('deleted_at');
            $table->timestamp('retention_until');
            $table->timestamps();
        });
        Schema::create('archived_contact_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('archived_contact_id')->constrained('archived_contacts');
            $table->foreignId('state_id')->nullable()->constrained('states');
            $table->foreignId('payout_state_id')->nullable()->constrained('payout_states');
            $table->string('signature_status')->nullable();
            $table->string('name');
            $table->string('type');
            $table->string('file');
            $table->string('date')->nullable();
            $table->timestamps();
        });

        DB::table('plans')->insert(['id' => 1]);
        DB::table('states')->insert(['id' => 2, 'label' => 'paid']);
        DB::table('payout_states')->insert(['id' => 3, 'label' => 'paid']);

        $this->diskRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'archived-contact-test-'.Str::uuid();
        Storage::set('public', Storage::build(['driver' => 'local', 'root' => $this->diskRoot]));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->diskRoot)) {
            Storage::disk('public')->deleteDirectory('test-data');
            rmdir($this->diskRoot);
        }

        parent::tearDown();
    }

    public function test_it_creates_downloadable_pdfs_for_all_five_archive_types(): void
    {
        $this->travelTo(now()->startOfSecond());

        (new ArchivedContactTestSeeder())->run();
        $this->assertSame(5, ArchivedContact::count());
        (new ArchivedContactTestSeeder())->run();

        $contacts = ArchivedContact::with('files')->get();
        $this->assertCount(10, $contacts);
        foreach (['full_name', 'email', 'company', 'organization_number'] as $field) {
            $this->assertCount(10, $contacts->pluck($field)->unique());
        }

        foreach ($contacts as $contact) {
            $createdAt = Carbon::parse($contact->account_created_at);
            $deletedAt = Carbon::parse($contact->deleted_at);
            $this->assertTrue($createdAt->lt($deletedAt));
            $this->assertTrue($deletedAt->betweenIncluded(now()->subDays(91), now()));
            $this->assertTrue(Carbon::parse($contact->retention_until)->eq($deletedAt->copy()->addYears(7)));
            $this->assertStringEndsWith('@example.test', $contact->email);
            $this->assertMatchesRegularExpression('/^\d{6}-\d{4}$/', $contact->organization_number);
            $files = $contact->files->keyBy('type');
            $this->assertCount(5, $files);
            $this->assertEqualsCanonicalizing(
                ['billings', 'agreements', 'documents', 'payouts', 'invoices'],
                $files->keys()->all()
            );
            $this->assertSame(2, $files['billings']->state_id);
            $this->assertSame(2, $files['invoices']->state_id);
            $this->assertSame(3, $files['payouts']->payout_state_id);
            $signatureStatuses = ['created', 'sent', 'signed', 'delivered', 'reviewed', 'delivery_issues', 'failed', 'cancelled'];
            $this->assertContains($files['agreements']->signature_status, $signatureStatuses);
            $this->assertContains($files['documents']->signature_status, $signatureStatuses);

            foreach ($files as $file) {
                $this->assertTrue(Carbon::parse($file->date)->betweenIncluded($createdAt, $deletedAt));
                $this->assertSame($file->name, basename($file->file));
                $this->assertTrue(Storage::disk('public')->exists($file->file));
                $this->assertStringStartsWith('%PDF-', Storage::disk('public')->get($file->file));
                $this->assertSame(1, (new Fpdi())->setSourceFile(Storage::disk('public')->path($file->file)));
            }
        }

        $this->assertNotSame($contacts[0]->files[0]->file, $contacts[1]->files[0]->file);
    }

    public function test_it_requires_seeded_reference_data(): void
    {
        DB::table('plans')->delete();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('A plan, billing state, and payout state are required');

        (new ArchivedContactTestSeeder())->run();
    }

    public function test_it_rolls_back_records_and_removes_pdfs_when_seeding_fails(): void
    {
        DB::unprepared("CREATE TRIGGER fail_archive_file BEFORE INSERT ON archived_contact_files
            WHEN NEW.type = 'documents' AND (SELECT COUNT(*) FROM archived_contacts) = 2
            BEGIN SELECT RAISE(FAIL, 'test failure'); END");

        try {
            (new ArchivedContactTestSeeder())->run();
            $this->fail('The seeder should have failed.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('test failure', $exception->getMessage());
        }

        $this->assertSame(0, DB::table('archived_contacts')->count());
        $this->assertSame(0, DB::table('archived_contact_files')->count());
        $this->assertSame([], Storage::disk('public')->allFiles('test-data'));
    }

    public function test_it_cannot_run_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('cannot run in production');

        (new ArchivedContactTestSeeder())->run();
    }
}

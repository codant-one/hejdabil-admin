<?php

namespace Tests\Feature;

use App\Models\ArchivedContact;
use Carbon\Carbon;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class PurgeExpiredArchivedContactsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => true,
        ]);
        DB::purge('sqlite');
        Storage::fake('public');
        $this->travelTo(Carbon::parse('2026-12-13 12:00:00'));

        Schema::create('archived_contacts', function (Blueprint $table) {
            $table->id();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamp('retention_until')->nullable();
            $table->timestamps();
        });
        Schema::create('archived_contact_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('archived_contact_id')->constrained('archived_contacts')->cascadeOnDelete();
            $table->string('file')->nullable();
            $table->timestamps();
        });
        foreach (['billings', 'agreements', 'documents', 'supplier_invoices', 'payouts'] as $name) {
            Schema::create($name, function (Blueprint $table) use ($name) {
                $table->id();
                $table->string($name === 'payouts' ? 'image' : 'file')->nullable();
            });
        }
    }

    private function contact(string $createdAt, array $attributes = []): ArchivedContact
    {
        return ArchivedContact::create(array_merge([
            'created_at' => $createdAt,
            'deleted_at' => now(),
            'retention_until' => now()->addYears(7),
        ], $attributes));
    }

    private function file(ArchivedContact $contact, ?string $path, bool $write = true): void
    {
        $contact->files()->create(['file' => $path]);
        if ($path !== null && $write) {
            Storage::disk('public')->put($path, 'Test PDF content');
        }
    }

    public function test_it_uses_created_at_and_removes_all_related_records_and_files_at_seven_years(): void
    {
        $old = $this->contact('2018-12-13 12:00:00', ['retention_until' => '2050-01-01 00:00:00']);
        $boundary = $this->contact('2019-12-13 12:00:00');
        $recent = $this->contact('2019-12-13 12:00:01', [
            'deleted_at' => '2000-01-01 00:00:00',
            'retention_until' => '2007-01-01 00:00:00',
        ]);

        foreach ([$old, $boundary] as $contact) {
            foreach (['billings', 'agreements', 'documents', 'payouts', 'invoices'] as $type) {
                $this->file($contact, "archives/{$contact->id}/{$type}.pdf");
            }
        }
        $this->file($recent, 'archives/recent.pdf');
        Storage::disk('public')->put('unrelated.pdf', 'Keep this file');

        $this->artisan('archived-contacts:purge-expired')
            ->expectsOutput('Permanently removed archived contacts: 2')
            ->assertSuccessful();

        $this->assertDatabaseMissing('archived_contacts', ['id' => $old->id]);
        $this->assertDatabaseMissing('archived_contacts', ['id' => $boundary->id]);
        $this->assertDatabaseHas('archived_contacts', ['id' => $recent->id]);
        $this->assertSame(1, DB::table('archived_contact_files')->count());
        $this->assertEqualsCanonicalizing(
            ['archives/recent.pdf', 'unrelated.pdf'],
            Storage::disk('public')->allFiles()
        );
        $this->artisan('archived-contacts:purge-expired')
            ->expectsOutput('Permanently removed archived contacts: 0')
            ->assertSuccessful();
    }

    public function test_dry_run_keeps_records_and_files_unchanged(): void
    {
        $contact = $this->contact('2018-01-01 00:00:00');
        $this->file($contact, 'archives/test.pdf');

        $this->artisan('archived-contacts:purge-expired', ['--dry-run' => true])
            ->expectsOutput('Dry run: 1 archived contacts would be permanently removed.')
            ->assertSuccessful();

        $this->assertDatabaseHas('archived_contacts', ['id' => $contact->id]);
        $this->assertSame(1, $contact->files()->count());
        $this->assertTrue(Storage::disk('public')->exists('archives/test.pdf'));
    }

    public function test_it_preserves_files_referenced_by_another_archive_or_source_record(): void
    {
        $old = $this->contact('2018-01-01 00:00:00');
        $recent = $this->contact('2026-01-01 00:00:00');
        $this->file($old, 'archives/shared.pdf');
        $this->file($recent, '/archives/shared.pdf', false);
        $this->file($old, 'archives/in-use.pdf');
        DB::table('billings')->insert(['file' => 'archives/in-use.pdf']);

        $this->artisan('archived-contacts:purge-expired')->assertSuccessful();

        $this->assertDatabaseMissing('archived_contacts', ['id' => $old->id]);
        $this->assertDatabaseHas('archived_contacts', ['id' => $recent->id]);
        $this->assertTrue(Storage::disk('public')->exists('archives/shared.pdf'));
        $this->assertTrue(Storage::disk('public')->exists('archives/in-use.pdf'));
    }

    public function test_shared_files_are_deleted_when_all_referencing_archives_expire(): void
    {
        $first = $this->contact('2018-01-01 00:00:00');
        $second = $this->contact('2019-01-01 00:00:00');
        $this->file($first, 'archives/shared.pdf');
        $this->file($second, 'archives/shared.pdf', false);

        $this->artisan('archived-contacts:purge-expired')->assertSuccessful();

        $this->assertSame(0, ArchivedContact::count());
        $this->assertSame(0, DB::table('archived_contact_files')->count());
        $this->assertFalse(Storage::disk('public')->exists('archives/shared.pdf'));
    }

    public function test_missing_files_and_contacts_without_files_can_be_removed(): void
    {
        $contact = $this->contact('2018-01-01 00:00:00');
        $this->contact('2018-02-01 00:00:00');
        $this->file($contact, 'archives/missing.pdf', false);
        $this->file($contact, null);

        $this->artisan('archived-contacts:purge-expired')->assertSuccessful();

        $this->assertSame(0, ArchivedContact::count());
        $this->assertSame(0, DB::table('archived_contact_files')->count());
    }

    public function test_a_failed_file_deletion_keeps_records_for_retry_and_reports_failure(): void
    {
        $contact = $this->contact('2018-01-01 00:00:00');
        $this->file($contact, 'archives/test.pdf');
        $other = $this->contact('2018-02-01 00:00:00');
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('exists')->once()->with('archives/test.pdf')->andReturn(true);
        $disk->shouldReceive('delete')->once()->with('archives/test.pdf')->andReturn(false);
        Storage::shouldReceive('disk')->once()->with('public')->andReturn($disk);

        $this->artisan('archived-contacts:purge-expired')->assertFailed();

        $this->assertDatabaseHas('archived_contacts', ['id' => $contact->id]);
        $this->assertDatabaseMissing('archived_contacts', ['id' => $other->id]);
        $this->assertSame(1, $contact->files()->count());
    }

    public function test_unsafe_paths_do_not_delete_records_or_files_outside_the_archive(): void
    {
        $contact = $this->contact('2018-01-01 00:00:00');
        $this->file($contact, '../outside.pdf', false);
        Storage::disk('public')->put('safe.pdf', 'Keep this file');

        $this->artisan('archived-contacts:purge-expired')->assertFailed();

        $this->assertDatabaseHas('archived_contacts', ['id' => $contact->id]);
        $this->assertSame(1, $contact->files()->count());
        $this->assertTrue(Storage::disk('public')->exists('safe.pdf'));
    }

    public function test_leap_day_cutoff_does_not_expire_march_records_early(): void
    {
        $this->travelTo(Carbon::parse('2028-02-29 12:00:00'));
        $expired = $this->contact('2021-02-28 12:00:00');
        $recent = $this->contact('2021-03-01 00:00:00');

        $this->artisan('archived-contacts:purge-expired')->assertSuccessful();

        $this->assertDatabaseMissing('archived_contacts', ['id' => $expired->id]);
        $this->assertDatabaseHas('archived_contacts', ['id' => $recent->id]);
    }
}

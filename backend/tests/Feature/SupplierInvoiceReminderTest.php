<?php

namespace Tests\Feature;

use App\Http\Controllers\SupplierInvoiceController;
use App\Jobs\SendEmailJob;
use App\Models\SupplierInvoice;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use ReflectionProperty;
use Tests\TestCase;

class SupplierInvoiceReminderTest extends TestCase
{
    private string $storageRoot;
    private string $reminderPath = 'pdfs/test-supplier-påminnelse-abonnemang-123.pdf';
    private object $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storageRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'supplier-reminder-'.bin2hex(random_bytes(8));
        mkdir($this->storageRoot);
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'filesystems.disks.public.root' => $this->storageRoot,
        ]);
        DB::purge('sqlite');
        Storage::forgetDisk('public');
        Queue::fake();

        $this->actor = new class {
            public int $id = 10;
            public bool $admin = true;
            public bool $permission = true;

            public function hasAnyRole($roles) { return $this->admin; }
            public function can($permission) { return $this->permission; }
            public function getRoleNames() { return collect(['Administrator']); }
        };
        Auth::shouldReceive('check')->andReturn(true);
        Auth::shouldReceive('user')->andReturn($this->actor);

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('email')->nullable();
            $table->softDeletes();
        });
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->softDeletes();
        });
        Schema::create('user_details', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->primary();
            foreach (['company', 'organization_number', 'address', 'postal_code', 'street'] as $field) {
                $table->string($field)->nullable();
            }
        });
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->integer('type_id');
            $table->softDeletes();
        });
        Schema::create('supplier_invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('supplier_id');
            $table->integer('state_id');
            $table->string('invoice_id');
            $table->date('invoice_date');
            $table->date('due_date');
            $table->decimal('total');
            $table->string('file')->nullable();
            $table->string('reminder')->nullable();
            $table->text('detail');
            $table->string('payment_terms');
            $table->text('terms_and_conditions');
            $table->decimal('subtotal');
            $table->integer('tax');
            $table->decimal('amount_tax');
            $table->integer('rabatt')->default(0);
            $table->integer('discount')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('configs', function (Blueprint $table) {
            $table->id();
            $table->string('key');
            $table->text('value');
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

        DB::table('users')->insert(['id' => 1, 'name' => 'Test', 'last_name' => 'Supplier', 'email' => 'supplier@example.test']);
        DB::table('suppliers')->insert(['id' => 1, 'user_id' => 1]);
        DB::table('user_details')->insert([
            'user_id' => 1, 'company' => 'Test Supplier', 'organization_number' => '456',
            'address' => 'Test Street', 'postal_code' => '12345', 'street' => 'Stockholm',
        ]);
        DB::table('invoices')->insert(['name' => 'Beskrivning', 'type_id' => 1]);
        DB::table('supplier_invoices')->insert([
            'id' => 5, 'supplier_id' => 1, 'state_id' => 8, 'invoice_id' => '123',
            'invoice_date' => '2026-01-01', 'due_date' => '2026-01-11', 'total' => 125,
            'file' => 'invoice.pdf',
            'detail' => json_encode([[['id' => 1, 'value' => 'Systemabonnemang']]]),
            'payment_terms' => '10 dagar netto', 'terms_and_conditions' => 'Test terms',
            'subtotal' => 100, 'tax' => 25, 'amount_tax' => 25,
        ]);
        DB::table('configs')->insert([
            'key' => 'featured_company',
            'value' => json_encode(['company' => 'Bilflogg', 'organization_number' => '123', 'email' => 'billing@example.test']),
        ]);
        DB::table('configs')->insert([
            'key' => 'featured_color',
            'value' => json_encode(['primary_color' => '#123456', 'secondary_color' => '#ABCDEF']),
        ]);
        Storage::disk('public')->put('invoice.pdf', '%PDF test');
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        $file = $this->storageRoot.DIRECTORY_SEPARATOR.'invoice.pdf';
        if (is_file($file)) unlink($file);
        Storage::disk('public')->delete($this->reminderPath);
        $pdfDirectory = $this->storageRoot.DIRECTORY_SEPARATOR.'pdfs';
        if (is_dir($pdfDirectory)) rmdir($pdfDirectory);
        if (is_dir($this->storageRoot)) rmdir($this->storageRoot);
        DB::disconnect('sqlite');
        parent::tearDown();
    }

    public function test_overdue_reminder_generates_and_attaches_a_separate_supplier_reminder_pdf(): void
    {
        $response = (new SupplierInvoiceController)->reminder(5);

        $this->assertSame(200, $response->getStatusCode());
        Queue::assertPushedOn('emails', SendEmailJob::class, function ($job) {
            $property = fn ($name) => (new ReflectionProperty($job, $name))->getValue($job);
            $this->assertSame('emails.invoices.reminder', $property('view'));
            $this->assertSame('supplier@example.test', $property('to'));
            $this->assertSame(Storage::disk('public')->path($this->reminderPath), $property('attachments')[0]['path']);
            $this->assertSame(basename($this->reminderPath), $property('attachments')[0]['as']);
            $data = $property('data');
            $this->assertSame('123', $data['billing']->invoice_id);
            $this->assertSame('#123456', $data['company']->primary_color);
            $this->assertSame('#ABCDEF', $data['company']->secondary_color);
            $this->assertSame(asset('storage/'.$this->reminderPath), $data['pdfFile']);
            $this->assertStringContainsString('123', view('emails.invoices.reminder', $data)->render());
            return true;
        });
        $this->assertDatabaseHas('supplier_invoices', ['id' => 5, 'file' => 'invoice.pdf', 'reminder' => $this->reminderPath]);
        $this->assertStringStartsWith('%PDF-', Storage::disk('public')->get($this->reminderPath));
        $this->assertSame('%PDF test', Storage::disk('public')->get('invoice.pdf'));
        $this->assertDatabaseHas('supplier_activities', ['entity_id' => 5, 'action_type' => 'create_reminder']);
    }

    public function test_reminder_layout_matches_the_supplier_invoice_except_for_its_title(): void
    {
        $billing = SupplierInvoice::with('supplier.user.userDetail')->find(5);
        $company = (object) ['company' => 'Bilflogg'];
        $types = collect();
        $invoices = json_decode($billing->detail, true);
        $data = compact('billing', 'company', 'types', 'invoices');
        $invoice = trim(view('pdfs.invoices.suppliers', $data)->render());
        $reminder = trim(view('pdfs.reminders.suppliers', $data)->render());

        $this->assertStringContainsString('PÅMINNELSE', $reminder);
        $this->assertSame(
            str_replace(['Fakturamall', 'FAKTURA'], ['Påminnelse', 'PÅMINNELSE'], $invoice),
            $reminder
        );
    }

    public function test_reminder_is_regenerated_without_requiring_the_original_pdf(): void
    {
        Storage::disk('public')->delete('invoice.pdf');
        Storage::disk('public')->put($this->reminderPath, 'old reminder');

        $response = (new SupplierInvoiceController)->reminder(5);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('%PDF-', Storage::disk('public')->get($this->reminderPath));
        Queue::assertPushed(SendEmailJob::class, 1);
    }

    public function test_reminders_reject_ineligible_invoices_and_missing_recipient(): void
    {
        $controller = new SupplierInvoiceController;
        $this->assertSame(404, $controller->reminder(999)->getStatusCode());
        DB::table('supplier_invoices')->where('id', 5)->update(['state_id' => 7]);
        $this->assertSame(422, $controller->reminder(5)->getStatusCode());
        DB::table('supplier_invoices')->where('id', 5)->update(['state_id' => 8]);
        DB::table('users')->where('id', 1)->update(['email' => null]);
        $this->assertSame(422, $controller->reminder(5)->getStatusCode());
        Queue::assertNothingPushed();
    }

    public function test_only_authorized_admins_can_send_reminders(): void
    {
        $controller = new SupplierInvoiceController;
        $this->actor->admin = false;
        $this->assertSame(403, $controller->reminder(5)->getStatusCode());
        $this->actor->admin = true;
        $this->actor->permission = false;
        $this->assertSame(403, $controller->reminder(5)->getStatusCode());
        Queue::assertNothingPushed();
    }

    public function test_queued_email_fails_if_its_required_pdf_is_removed(): void
    {
        (new SupplierInvoiceController)->reminder(5);
        $job = Queue::pushed(SendEmailJob::class)->first();
        Storage::disk('public')->delete($this->reminderPath);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Required email attachment is missing.');
        $job->handle();
    }

    private function prepareReminderCommand(): void
    {
        Schema::create('billings', function (Blueprint $table) {
            $table->id();
            $table->integer('state_id');
            $table->string('reminder')->nullable();
            $table->softDeletes();
        });
        foreach (['agreements', 'documents'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->boolean('send_reminder')->default(false);
                $table->softDeletes();
            });
        }
        Schema::create('tokens', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agreement_id')->nullable();
            $table->unsignedBigInteger('document_id')->nullable();
            $table->string('signature_status');
        });
    }

    public function test_automatic_supplier_reminder_sends_once_without_extra_days_or_general_settings(): void
    {
        $this->prepareReminderCommand();
        $this->travelTo(now()->setDate(2026, 1, 12)->startOfDay());
        DB::table('configs')->insert([
            'key' => 'featured_billings',
            'value' => json_encode(['send_reminder' => 0, 'due_date' => 30]),
        ]);
        foreach ([
            6 => ['state_id' => 7],
            7 => ['due_date' => '2026-01-13'],
            8 => ['reminder' => 'existing-reminder.pdf'],
            9 => ['state_id' => 4],
        ] as $id => $changes) {
            $copy = (array) DB::table('supplier_invoices')->find(5);
            DB::table('supplier_invoices')->insert(array_replace($copy, ['id' => $id], $changes));
        }

        $this->artisan('reminders:send')->assertSuccessful();
        $this->artisan('reminders:send')->assertSuccessful();

        Queue::assertPushedOn('emails', SendEmailJob::class, function ($job) {
            $data = (new ReflectionProperty($job, 'data'))->getValue($job);
            $attachments = (new ReflectionProperty($job, 'attachments'))->getValue($job);
            return $data['billing']->id === 5
                && $attachments[0]['path'] === Storage::disk('public')->path($this->reminderPath);
        });
        Queue::assertPushed(SendEmailJob::class, 1);
        $this->assertDatabaseHas('supplier_invoices', ['id' => 5, 'reminder' => $this->reminderPath]);
    }

    public function test_automatic_supplier_reminders_report_errors_and_continue_with_other_invoices(): void
    {
        $this->prepareReminderCommand();
        $copy = (array) DB::table('supplier_invoices')->find(5);
        DB::table('supplier_invoices')->insert(array_replace($copy, ['id' => 4, 'supplier_id' => 999]));

        $this->artisan('reminders:send')->assertFailed();

        Queue::assertPushed(SendEmailJob::class, 1);
        $this->assertDatabaseHas('supplier_invoices', ['id' => 4, 'reminder' => null]);
        $this->assertDatabaseHas('supplier_invoices', ['id' => 5, 'reminder' => $this->reminderPath]);
    }

    public function test_queue_failure_does_not_mark_an_automatic_reminder_as_sent(): void
    {
        $this->prepareReminderCommand();
        Bus::shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('Queue unavailable'));

        $this->artisan('reminders:send')->assertFailed();

        $this->assertDatabaseHas('supplier_invoices', ['id' => 5, 'reminder' => null]);
        Queue::assertNothingPushed();
    }

    public function test_scheduler_marks_supplier_invoices_overdue_before_sending_reminders(): void
    {
        $commands = collect(app(Schedule::class)->events())->pluck('command')->values();
        $alerts = $commands->search(fn ($command) => str_contains($command, 'alerts:generate'));
        $reminders = $commands->search(fn ($command) => str_contains($command, 'reminders:send'));

        $this->assertNotFalse($alerts);
        $this->assertNotFalse($reminders);
        $this->assertLessThan($reminders, $alerts);
    }
}

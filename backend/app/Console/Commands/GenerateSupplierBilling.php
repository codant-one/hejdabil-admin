<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Transport\FailoverTransport;
use Symfony\Component\Mailer\Transport\RoundRobinTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;

use App\Events\UserNotificationEvent;

use Carbon\Carbon;
use PDF;

use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\Config;
use App\Models\Invoice;
use App\Models\SettingColor;
use App\Models\SmsMessage;
use App\Models\Notification;

class GenerateSupplierBilling extends Command
{
    // Note: In this project, supplier invoices are stored in the SupplierInvoice model (supplier_invoices table).
    private const SWEDISH_MONTHS = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Mars',
        4 => 'April',
        5 => 'Maj',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Augusti',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'December',
    ];

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'supplier:generate-billing';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Generate supplier billing';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        $today = Carbon::today();

        $successCount = 0;
        $errorCount = 0;
        $skippedCount = 0;

        do {
            $createdInPass = 0;

            $suppliers = $this->getSuppliers($today);

            foreach ($suppliers as $supplier) {
                try {
                    $created = $this->processBilling($supplier);

                    if ($created) {
                        $successCount++;
                        $createdInPass++;
                    } else {
                        $skippedCount++;
                    }
                } catch (\Throwable $e) {
                    $errorCount++;

                    Log::error('Failed to generate supplier billing', [
                        'supplier_id' => $supplier->id,
                        'message' => $e->getMessage(),
                    ]);
                }
            }
        } while ($createdInPass > 0);

        $this->printSummary($successCount, $skippedCount, $errorCount);

        return 0;
    }

    private function getSuppliers(Carbon $today)
    {
        return Supplier::with('plan')
            ->where('state_id', 2)
            ->whereNotNull('start_date')
            ->whereNotNull('end_date')
            ->whereNotNull('next_billing_date')
            ->whereDate('next_billing_date', '<=', $today)
            ->get();
    }

    private function processBilling(Supplier $supplier): bool
    {
        return DB::transaction(function () use ($supplier) {
            $today = Carbon::today();
            $lockedSupplier = Supplier::where('id', $supplier->id)->lockForUpdate()->first();
            $createdAny = false;

            $billingCursor = $lockedSupplier->next_billing_date
                ? Carbon::parse($lockedSupplier->next_billing_date)->startOfDay()
                : ($lockedSupplier->start_date ? Carbon::parse($lockedSupplier->start_date)->startOfDay() : null);

            while ($billingCursor && $billingCursor->lte($today)) {
                $periodStart = (clone $billingCursor)->startOfDay();
                $periodEnd = $supplier->is_yearly
                    ? (clone $periodStart)->addYear()
                    : (clone $periodStart)->addMonth();
                $billingPeriod = $periodStart->format('y.m.d') . ' - ' . $periodEnd->format('y.m.d');

                // Comprueba si ya existe una factura (automática o manual) cuyo periodo
                // se solape con el que se va a facturar. Devuelve hasta qué fecha llega
                // la cobertura (fin exclusivo) o null si no está cubierto.
                $coveredUntil = $this->getCoveredUntil($lockedSupplier->id, $periodStart, $periodEnd);

                if ($coveredUntil) {
                    // Saltar hasta donde llega la factura que ya cubre este periodo
                    $billingCursor = (clone $coveredUntil)->startOfDay();
                    $lockedSupplier->next_billing_date = $billingCursor;
                    $lockedSupplier->save();

                    continue;
                }

                $maxInvoiceId = 
                    SupplierInvoice::latest('invoice_id')
                        ->first()
                        ->invoice_id ?? 0;

                $invoiceId = ((int) $maxInvoiceId) + 1;

                $pricePlan = $supplier->is_yearly
                    ? $supplier->plan->price_annual
                    : $supplier->plan->price_month;

                $smsSummary = [
                    'count' => 0,
                    'unit_price' => $supplier->sms_price ?? 1.0,
                    'total' => 0.0,
                    'from' => null,
                    'to' => null,
                ];

                if ($supplier->is_yearly === 0) {// mensual
                    // Los SMS se facturan por mes vencido: el periodo anterior al de la suscripción.
                    // Ej.: suscripción 26.09.01 - 26.10.01 => SMS 26.08.01 - 26.09.01
                    $smsPeriodStart = (clone $periodStart)->subMonthNoOverflow()->startOfDay();
                    $smsPeriodEnd = (clone $periodStart)->startOfDay();

                    $filterStart = (clone $smsPeriodStart)->startOfDay();
                    $filterEnd = (clone $smsPeriodEnd)->endOfDay();

                    $totalSMS = $this->getTeamDocumentTotalCount(
                        SmsMessage::query()->where('supplier_id', $supplier->id)->where('billable_count', '>', 0),
                        $filterStart,
                        $filterEnd
                    );

                    $smsSummary = [
                        'count' => $totalSMS,
                        'unit_price' => $supplier->sms_price ?? 1.0,
                        'total' => round($totalSMS * ($supplier->sms_price ?? 1.0), 2),
                        'from' => $smsPeriodStart,
                        'to' => $smsPeriodEnd,
                    ];
                }

                $details = $this->buildBillingDetail($supplier, $periodStart, $periodEnd, $pricePlan, $smsSummary);

                $tax = 25;
                $price = $pricePlan + (($supplier->is_yearly === 0) ? (float) ($smsSummary['total'] ?? 0) : 0);
                $amountTax = round(($price * $tax) / 100, 2);
                $subtotal = $price;
                $total = $price + $amountTax;

                $billing = SupplierInvoice::create([
                    'user_id' => null,
                    'supplier_id' => $supplier->id,
                    'state_id' => 4,
                    'billing_period' => $billingPeriod,
                    'is_sent' => 0,
                    'sent_at' => null,
                    'invoice_id' => $invoiceId,
                    'invoice_date' => Carbon::now(),
                    'due_date' => Carbon::now()->addDays(10),
                    'payment_terms' => '10 dagar netto',
                    'terms_and_conditions' => 'Efter förfallodagen debiteras ränta enligt räntelagen',
                    'subtotal' => $subtotal,
                    'tax' => $tax,
                    'amount_tax' => $amountTax,
                    'total' => $total,
                    'amount_discount' => 0,
                    'rabatt' => 0,
                    'discount' => 0,
                    'detail' => $details,
                ]);

                $createdAny = true;

                $billingCursor = (clone $periodEnd)->startOfDay();
                $lockedSupplier->next_billing_date = $billingCursor;
                $lockedSupplier->save();

                $this->generatePdf($billing);
                $this->sendNotification($billing);

                DB::afterCommit(function () use ($billing) {
                    $context = [
                        'billing_id' => $billing->id,
                        'supplier_id' => $billing->supplier_id,
                    ];

                    try {
                        if (!app()->environment(['staging', 'production'])) {
                            Log::warning('Supplier invoice email skipped', $context + [
                                'reason' => 'Environment is not staging or production',
                                'environment' => app()->environment(),
                            ]);

                            return;
                        }

                        if ($this->sendEmail($billing)) {
                            if (!$billing->update([
                                'is_sent' => 1,
                                'sent_at' => now(),
                            ])) {
                                Log::error('Supplier invoice email status update failed', $context + [
                                    'reason' => 'Saving delivery status was cancelled',
                                ]);
                            }
                        }
                    } catch (\Throwable $e) {
                        Log::error('Supplier invoice email processing failed', $context + [
                            'reason' => $e->getMessage(),
                        ]);
                    }
                });
            }

            return $createdAny;
        });
    }

    /**
     * Si algún invoice existente se solapa con [$periodStart, $periodEnd),
     * devuelve la fecha hasta donde llega la cobertura (fin exclusivo). Si no, null.
     */
    private function getCoveredUntil(int $supplierId, Carbon $periodStart, Carbon $periodEnd): ?Carbon
    {
        $periods = SupplierInvoice::where('supplier_id', $supplierId)
            ->whereNotNull('billing_period')
            // ->where('state_id', '!=', X) // excluye aquí las facturas anuladas/canceladas si existen
            ->pluck('billing_period');

        $coveredUntil = null;

        foreach ($periods as $period) {
            $parts = array_map('trim', explode(' - ', $period));

            if (count($parts) !== 2) {
                continue;
            }

            try {
                $start = Carbon::createFromFormat('y.m.d', $parts[0])->startOfDay();
                $end = Carbon::createFromFormat('y.m.d', $parts[1])->startOfDay();
            } catch (\Throwable $e) {
                continue;
            }

            // Normalizar a fin exclusivo: las facturas manuales terminan el último
            // día del mes (26.06.30), las automáticas terminan el día 1 siguiente (26.10.01)
            if ($end->isSameDay($end->copy()->endOfMonth())) {
                $end = $end->copy()->addDay();
            }

            // ¿Se solapan?
            if ($start->lt($periodEnd) && $end->gt($periodStart)) {
                if (!$coveredUntil || $end->gt($coveredUntil)) {
                    $coveredUntil = $end;
                }
            }
        }

        return $coveredUntil;
    }

    private function buildBillingDetail(Supplier $supplier, ?Carbon $periodStart, ?Carbon $periodEnd, float $price, array $smsSummary = []): string
    {
        $supplier = Supplier::with(['user.userDetail'])->find($supplier->id);
        $formattedPrice = number_format($price, 2, '.', '');
        $period = ($periodStart ? $periodStart->format('y.m.d') : '-') . ' - ' . ($periodEnd ? $periodEnd->format('y.m.d') : '-');

        $details = [
            [
                ['id' => 1, 'value' => 'Bilflogg - Systemabonnemang (' . $supplier->plan->name . ')'],
                ['id' => 2, 'value' => 1],
                ['id' => 3, 'value' => $formattedPrice],
                ['id' => 4, 'value' => $formattedPrice],
                ['id' => 5, 'value' => 0],
                ['id' => 6, 'value' => false],
            ],
            [
                ['note' => 'Period: ' . $period],
            ],
        ];

        if ($supplier->is_yearly === 0) {// mensual
            $totalSMS = (int) ($smsSummary['count'] ?? 0);

            if ($totalSMS > 0) {
                $unitPrice = (float) ($smsSummary['unit_price'] ?? $supplier->sms_price ?? 1.0);
                $priceSMS = number_format((float) ($smsSummary['total'] ?? round($totalSMS * $unitPrice, 2)), 2, '.', '');

                // Periodo de SMS (mes anterior al de la suscripción)
                $from = $smsSummary['from'] ?? null;
                $to = $smsSummary['to'] ?? null;
                $time = ($from ? $from->format('y.m.d') : '-') . ' - ' . ($to ? $to->format('y.m.d') : '-');
                $companyName = $supplier->user?->userDetail?->company ?? 'Okänd';

                array_push(
                    $details,
                    [
                        ['id' => 1, 'value' => 'eSign - SMS (' . $companyName . ') ' . $time],
                        ['id' => 2, 'value' => $totalSMS],
                        ['id' => 3, 'value' => number_format($unitPrice, 2, '.', '')],
                        ['id' => 4, 'value' => $priceSMS],
                        ['id' => 5, 'value' => 0],
                        ['id' => 6, 'value' => false],
                    ]
                );
            }
        }

        return json_encode($details, true);
    }

    private function generatePdf(SupplierInvoice $billing): void
    {
        $supplier = Supplier::with(['user.userDetail'])->find($billing->supplier_id);
        $billing = SupplierInvoice::with(['supplier.user', 'user.userDetail'])->find($billing->id);
        $types = Invoice::all();
        $invoices = [];

        $configCompany = Config::getByKey('company') ?? ['value' => '[]'];
        $configLogo = Config::getByKey('logo') ?? ['value' => '[]'];
        $configColor = Config::getByKey('color') ?? ['value' => '[]'];
        $configBillings = Config::getByKey('billings') ?? ['value' => '[]'];

        $getValue = function ($cfg) {
            if (is_array($cfg)) {
                return $cfg['value'] ?? '[]';
            }

            if (is_object($cfg) && isset($cfg->value)) {
                return $cfg->value;
            }

            return '[]';
        };

        $decodeSafe = function ($raw) {
            $decoded = json_decode($raw);

            if (is_string($decoded)) {
                $decoded = json_decode($decoded);
            }

            if (!is_object($decoded)) {
                $decoded = (object) [];
            }

            return $decoded;
        };

        $company = $decodeSafe($getValue($configCompany));
        $logoObj = $decodeSafe($getValue($configLogo));
        $colorObj = $decodeSafe($getValue($configColor));
        $billingsObj = $decodeSafe($getValue($configBillings));

        $company->logo = $logoObj->logo ?? null;
        $company->type = $billingsObj->type ?? 1;
        $company->theme = $colorObj->theme ?? 0;

        $colorSettingId = $colorObj->setting_color_id ?? null;

        if ($colorSettingId) {
            $color = SettingColor::find($colorSettingId);

            $company->primary_color = $color->primary ?? '#4BBDAA';
            $company->secondary_color = $color->secondary ?? '#E8F6F4';
        } else {
            $company->primary_color = $colorObj->primary_color ?? '#4BBDAA';
            $company->secondary_color = $colorObj->secondary_color ?? '#E8F6F4';
        }

        $details = json_decode($billing->detail, true);

        foreach ($details as $row) {
            $invoices[] = $row;
        }

        if (!file_exists(storage_path('app/public/pdfs'))) {
            mkdir(storage_path('app/public/pdfs'), 0755, true);
        }

        PDF::loadView('pdfs.invoices.suppliers', compact('company', 'billing', 'types', 'invoices'))
            ->save(storage_path('app/public/pdfs') . '/' . Str::slug($supplier->user->userDetail->company) . '-abonnemang-' . $billing->invoice_id . '.pdf');

        $billing->file = 'pdfs/' . Str::slug($supplier->user->userDetail->company) . '-abonnemang-' . $billing->invoice_id . '.pdf';
        $billing->update();
    }

    private function printSummary(int $successCount, int $skippedCount, int $errorCount): void
    {
        $this->info("Invoices generated correctly: {$successCount}");
        $this->info("Invoices skipped (already billed): {$skippedCount}");

        if ($errorCount > 0) {
            $this->error("Errors during generation: {$errorCount}");
        }
    }

    private function getTeamDocumentTotalCount(
        $query,
        ?Carbon $filterStart = null,
        ?Carbon $filterEnd = null,
    ): int {
        $filteredQuery = clone $query;

        if ($filterStart && $filterEnd) {
            $filteredQuery = (clone $filteredQuery)
                ->whereNotNull('created_at')
                ->whereBetween('created_at', [
                    $filterStart->toDateTimeString(),
                    $filterEnd->toDateTimeString(),
                ]);
        }

        return (clone $filteredQuery)->count();
    }

    private function sendNotification(SupplierInvoice $billing): void
    {
        // Prepare data for notification
        $period = $billing->supplier->is_yearly === 0 ? 'månadsfaktura' : 'årsvis faktura';
        $title = 'Ny faktura tillgänglig';
        $subtitle = "Din {$period} har skapats och finns nu tillgänglig.";
        $text = 'Din faktura har skapats. Gå till Inställningar → Plan → Betalningshistorik för att granska och betala fakturan.';
        $color = 'primary';
        $icon = 'custom-facture';
        $route = '/dashboard/settings/plan#tab-billings';

        $dbNotification = Notification::create([
            'user_id' => $billing->supplier->user_id,
            'notification_id' => $billing->id,
            'title' => $title,
            'subtitle' => $subtitle,
            'text' => $text,
            'color' => $color,
            'icon' => $icon,
            'route' => $route,
            'read' => false,
        ]);

        // Preparar el mensaje de notificación para WebSocket
        $message = (object) [
            'id' => $dbNotification->id,
            'title' => $title,
            'subtitle' => $subtitle,
            'time' => now()->format('H:i:s'),
            'img' => null,
            'color' => $color,
            'icon' => $icon,
            'text' => $text,
            'route' => $route,
            'read' => false,
        ];

        // Enviar via WebSocket
        // Notificación privada
        $evento = new UserNotificationEvent($message, $billing->supplier->user_id);
        Event::dispatch($evento);
    }

    private function sendEmail(SupplierInvoice $billing): bool
    {
        $context = [
            'billing_id' => $billing->id,
            'supplier_id' => $billing->supplier_id,
        ];
        $billing = SupplierInvoice::with(['supplier.user'])->find($billing->id);

        if (!$billing || !$billing->supplier || !$billing->supplier->user || !$billing->supplier->user->email) {
            Log::warning('Supplier invoice email skipped', $context + [
                'reason' => 'Missing invoice, supplier, user or recipient email',
            ]);

            return false;
        }

        $mailerName = config('mail.default');

        if (in_array($mailerName, ['log', 'array'], true)) {
            Log::warning('Supplier invoice email skipped', $context + [
                'reason' => 'Default mailer does not deliver email',
                'mailer' => $mailerName,
            ]);

            return false;
        }

        $attachmentPath = $billing->file ? storage_path('app/public/' . ltrim($billing->file, '/')) : null;

        if (!$attachmentPath || !is_file($attachmentPath)) {
            Log::warning('Supplier invoice email skipped', $context + [
                'reason' => 'Invoice PDF attachment does not exist',
            ]);

            return false;
        }

        $configCompany = Config::getByKey('company') ?? ['value' => '[]'];
        $configLogo    = Config::getByKey('logo')    ?? ['value' => '[]'];

        // Extraer el "value" soportando array u object
        $getValue = function ($cfg) {
            if (is_array($cfg))
                return $cfg['value'] ?? '[]';
            if (is_object($cfg) && isset($cfg->value))
                return $cfg->value;
            return '[]';
        };

        $companyRaw = $getValue($configCompany);
        $logoRaw    = $getValue($configLogo);

        $decodeSafe = function ($raw) {
            $decoded = json_decode($raw);

            if (is_string($decoded))
                $decoded = json_decode($decoded);

            if (!is_object($decoded))
                $decoded = (object) [];

            return $decoded;
        };

        $company = $decodeSafe($companyRaw);
        $logoObj = $decodeSafe($logoRaw);

        $company->logo = $logoObj->logo ?? null;
        $logo = $company->logo ? asset('storage/' . $company->logo) : null;

        $userName = trim(($billing->supplier->user->name ?? '') . ' ' . ($billing->supplier->user->last_name ?? ''));

        $data = [
            'company' => $company,
            'billing' => $billing,
            'supplier' => $billing->supplier,
            'user' => $userName !== '' ? $userName : ($billing->supplier->user->email ?? ''),
            'title' => 'Ny faktura tillgänglig',
            'icon' => asset('/images/invoices.png'),
            'logo' => $logo
        ];

        $subject = 'Ny faktura tillgänglig';

        try {
            $mailer = Mail::mailer($mailerName);
            $transportName = config("mail.mailers.{$mailerName}.transport");

            if (in_array($transportName, ['log', 'array', 'failover', 'roundrobin'], true)) {
                $transport = $this->deliveryTransport($mailerName);

                if (!$transport) {
                    Log::warning('Supplier invoice email skipped', $context + [
                        'reason' => 'Mailer has no delivering transports',
                        'mailer' => $mailerName,
                    ]);

                    return false;
                }

                $mailer = clone $mailer;
                $mailer->setSymfonyTransport($transport);
            }

            $sentMessage = $mailer->send(
                'emails.invoices.suppliers',
                $data,
                function ($message) use ($billing, $attachmentPath, $subject) {
                    $message->from(config('mail.from.address'), config('mail.from.name'));
                    $message->to($billing->supplier->user->email)->subject($subject);
                    $message->attach($attachmentPath, [
                        'as' => \Illuminate\Support\Str::of($billing->file)->afterLast('/'),
                        'mime' => 'application/pdf',
                    ]);
                }
            );

            if (version_compare(app()->version(), '9.0.0', '<')) {
                if (!empty($mailer->failures())) {
                    Log::warning('Supplier invoice email failed', $context + [
                        'reason' => 'Mail transport reported rejected recipients',
                    ]);

                    return false;
                }
            } elseif (!$sentMessage) {
                Log::warning('Supplier invoice email failed', $context + [
                    'reason' => 'Mail transport did not confirm message acceptance',
                ]);

                return false;
            }
        } catch (\Throwable $e) {
            Log::error('Supplier invoice email failed', $context + [
                'reason' => $e->getMessage(),
            ]);

            return false;
        }

        Log::info('Supplier invoice email accepted by mail transport', $context + [
            'reason' => 'Message accepted for delivery',
            'mailer' => $mailerName,
        ]);

        return true;
    }

    private function deliveryTransport(string $mailerName, array $parents = []): ?TransportInterface
    {
        if (in_array($mailerName, $parents, true)) {
            throw new \RuntimeException('Circular mailer configuration: ' . $mailerName);
        }

        $config = config("mail.mailers.{$mailerName}");

        if (!is_array($config) || empty($config['transport'])) {
            throw new \RuntimeException('Invalid mailer configuration: ' . $mailerName);
        }

        if (in_array($config['transport'], ['log', 'array'], true)) {
            return null;
        }

        if (!in_array($config['transport'], ['failover', 'roundrobin'], true)) {
            return Mail::createSymfonyTransport($config);
        }

        $parents[] = $mailerName;
        $transports = [];

        foreach ($config['mailers'] ?? [] as $childMailer) {
            $transport = $this->deliveryTransport($childMailer, $parents);

            if ($transport) {
                $transports[] = $transport;
            }
        }

        if (!$transports) {
            return null;
        }

        return $config['transport'] === 'failover'
            ? new FailoverTransport($transports)
            : new RoundRobinTransport($transports);
    }
}
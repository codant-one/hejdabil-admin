<?php

namespace Database\Seeders;

use App\Models\ArchivedContact;
use FPDF;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * php artisan db:seed --class=ArchivedContactTestSeeder
 * Creates five randomized fictional contacts, each with five PDF files.
 */
class ArchivedContactTestSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('This seeder creates test data and cannot run in production.');
        }

        $planIds = DB::table('plans')->pluck('id')->all();
        $stateIds = DB::table('states')->whereIn('label', ['unpaid', 'paid', 'overdue', 'credit'])->pluck('id')->all();
        $payoutStateIds = DB::table('payout_states')->whereIn('label', ['created', 'sent', 'cancel', 'paid', 'failed', 'expired'])->pluck('id')->all();

        if (!$planIds || !$stateIds || !$payoutStateIds) {
            throw new RuntimeException('A plan, billing state, and payout state are required before running this seeder.');
        }

        $faker = fake('sv_SE');
        $pdf = new FPDF();
        $pdf->AddPage();
        $pdf->SetFont('Arial', '', 14);
        $pdf->Cell(0, 10, 'Archived contact test document', 0, 1);
        $pdf->Cell(0, 10, 'This document contains fictional test data.', 0, 1);
        $contents = $pdf->Output('S');

        $disk = Storage::disk('public');
        $writtenPaths = [];

        try {
            DB::transaction(function () use ($planIds, $stateIds, $payoutStateIds, $faker, $disk, $contents, &$writtenPaths) {
                for ($index = 0; $index < 5; $index++) {
                    $directory = 'test-data/archived-contacts/'.Str::uuid();
                    $deletedAt = now()->subDays($faker->numberBetween(0, 90))->subSeconds($faker->numberBetween(0, 86399));
                    $createdAt = $deletedAt->copy()->subYears($faker->numberBetween(1, 5));
                    $contact = ArchivedContact::create([
                        'original_user_id' => $faker->numberBetween(1000000000, 2000000000),
                        'plan_id' => $faker->randomElement($planIds),
                        'avatar_id' => 5,
                        'full_name' => $faker->unique()->name(),
                        'email' => Str::uuid().'@example.test',
                        'avatar' => '',
                        'company' => $faker->unique()->company(),
                        'organization_number' => $faker->unique()->numerify('######-####'),
                        'account_created_at' => $createdAt,
                        'deleted_at' => $deletedAt,
                        'retention_until' => $deletedAt->copy()->addYears(7),
                    ]);

                    $signatureStatuses = ['created', 'sent', 'signed', 'delivered', 'reviewed', 'delivery_issues', 'failed', 'cancelled'];
                    $types = [
                        'billings' => ['state_id' => $faker->randomElement($stateIds)],
                        'agreements' => ['signature_status' => $faker->randomElement($signatureStatuses)],
                        'documents' => ['signature_status' => $faker->randomElement($signatureStatuses)],
                        'payouts' => ['payout_state_id' => $faker->randomElement($payoutStateIds)],
                        'invoices' => ['state_id' => $faker->randomElement($stateIds)],
                    ];

                    foreach ($types as $type => $attributes) {
                        $name = $type.'-'.Str::lower(Str::random(8)).'.pdf';
                        $path = $directory.'/'.$name;
                        $writtenPaths[] = $path;

                        if (!$disk->put($path, $contents)) {
                            throw new RuntimeException("Could not write test PDF: {$path}");
                        }

                        $contact->files()->create(array_merge($attributes, [
                            'name' => $name,
                            'type' => $type,
                            'file' => $path,
                            'date' => $faker->dateTimeBetween($createdAt, $deletedAt)->format('Y-m-d H:i:s'),
                        ]));
                    }
                }
            });
        } catch (Throwable $exception) {
            foreach ($writtenPaths as $path) {
                if ($disk->exists($path) && !$disk->delete($path)) {
                    throw new RuntimeException("Could not remove test PDF after seeding failed: {$path}", 0, $exception);
                }
            }

            throw $exception;
        }

        $this->command?->info('Created five randomized test archived contacts with 25 PDF files.');
    }
}

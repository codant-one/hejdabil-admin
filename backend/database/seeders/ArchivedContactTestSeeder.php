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
 */
class ArchivedContactTestSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('This seeder creates test data and cannot run in production.');
        }

        $planId = DB::table('plans')->orderBy('id')->value('id');
        $stateId = DB::table('states')->where('label', 'paid')->value('id');
        $payoutStateId = DB::table('payout_states')->where('label', 'paid')->value('id');

        if (!$planId || !$stateId || !$payoutStateId) {
            throw new RuntimeException('A plan, paid state, and paid payout state are required before running this seeder.');
        }

        $pdf = new FPDF();
        $pdf->AddPage();
        $pdf->SetFont('Arial', '', 14);
        $pdf->Cell(0, 10, 'Archived contact test document', 0, 1);
        $pdf->Cell(0, 10, 'This document contains fictional test data.', 0, 1);
        $contents = $pdf->Output('S');

        $disk = Storage::disk('public');
        $directory = 'test-data/archived-contacts/'.Str::uuid();
        $writtenPaths = [];

        try {
            $contact = DB::transaction(function () use ($planId, $stateId, $payoutStateId, $disk, $directory, $contents, &$writtenPaths) {
                $contact = ArchivedContact::create([
                    'original_user_id' => 0,
                    'plan_id' => $planId,
                    'avatar_id' => 5,
                    'full_name' => 'Test Contact',
                    'email' => 'archived-contact@example.test',
                    'avatar' => '',
                    'company' => 'Archived Company',
                    'organization_number' => '000000-0000',
                    'account_created_at' => now()->subYear(),
                    'deleted_at' => now(),
                    'retention_until' => now()->addYears(7),
                ]);

                $types = [
                    'billings' => ['state_id' => $stateId],
                    'agreements' => ['signature_status' => 'signed'],
                    'documents' => ['signature_status' => 'signed'],
                    'payouts' => ['payout_state_id' => $payoutStateId],
                    'invoices' => ['state_id' => $stateId],
                ];

                foreach ($types as $type => $attributes) {
                    $name = $type.'.pdf';
                    $path = $directory.'/'.$name;
                    $writtenPaths[] = $path;

                    if (!$disk->put($path, $contents)) {
                        throw new RuntimeException("Could not write test PDF: {$path}");
                    }

                    $contact->files()->create(array_merge($attributes, [
                        'name' => $name,
                        'type' => $type,
                        'file' => $path,
                        'date' => now()->subMonth()->toDateTimeString(),
                    ]));
                }

                return $contact;
            });
        } catch (Throwable $exception) {
            foreach ($writtenPaths as $path) {
                if ($disk->exists($path) && !$disk->delete($path)) {
                    throw new RuntimeException("Could not remove test PDF after seeding failed: {$path}", 0, $exception);
                }
            }

            throw $exception;
        }

        $this->command?->info("Created test archived contact #{$contact->id} with five PDF files.");
    }
}

<?php

namespace App\Console\Commands;

use App\Models\ArchivedContact;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;
use RuntimeException;

/**
 * Preview: php artisan archived-contacts:purge-expired --dry-run
 * Delete: php artisan archived-contacts:purge-expired
 */
class PurgeExpiredArchivedContacts extends Command
{
    protected $signature = 'archived-contacts:purge-expired
                            {--dry-run : Preview expired contacts without deleting records or files}';

    protected $description = 'Permanently remove archived contacts and their files seven years after created_at';

    public function handle(): int
    {
        $cutoff = now()->subYearsNoOverflow(7);
        $query = ArchivedContact::where('created_at', '<=', $cutoff);

        if ($this->option('dry-run')) {
            $this->info("Dry run: {$query->count()} archived contacts would be permanently removed.");
            $this->info("Created at cutoff: {$cutoff->toDateTimeString()}. No records or files were changed.");

            return self::SUCCESS;
        }

        $disk = Storage::disk('public');
        $removed = 0;
        $failed = 0;

        $query->chunkById(100, function ($contacts) use ($cutoff, $disk, &$removed, &$failed) {
            foreach ($contacts as $candidate) {
                try {
                    $deleted = DB::transaction(function () use ($candidate, $cutoff, $disk) {
                        $contact = ArchivedContact::whereKey($candidate->id)
                            ->where('created_at', '<=', $cutoff)
                            ->lockForUpdate()
                            ->first();

                        if ($contact === null) {
                            return false;
                        }

                        $paths = $contact->files()->lockForUpdate()->get()->pluck('file')
                            ->filter(fn ($path) => $path !== null && $path !== '')
                            ->map(fn ($path) => $this->relativePath($path))
                            ->unique();

                        foreach ($paths as $path) {
                            if ($this->isStillReferenced($path, $contact->id)) {
                                Log::info('Expired archive file preserved because it is still referenced.', [
                                    'archived_contact_id' => $contact->id,
                                    'file' => $path,
                                ]);
                                continue;
                            }

                            if (!$disk->exists($path)) {
                                Log::warning('Expired archived contact file is already missing.', [
                                    'archived_contact_id' => $contact->id,
                                    'file' => $path,
                                ]);
                                continue;
                            }

                            if (!$disk->delete($path)) {
                                throw new RuntimeException("Could not delete archived contact file: {$path}");
                            }
                        }

                        // Keep the database records available for retry if file removal fails.
                        $contact->files()->delete();
                        $contact->delete();

                        return true;
                    });

                    if ($deleted) {
                        $removed++;
                    }
                } catch (QueryException | FilesystemException | RuntimeException $exception) {
                    $failed++;
                    Log::error('Failed to purge expired archived contact.', [
                        'archived_contact_id' => $candidate->id,
                        'exception' => $exception,
                    ]);
                    $this->error("Archived contact #{$candidate->id}: {$exception->getMessage()}");
                }
            }
        });

        $this->info("Permanently removed archived contacts: {$removed}");

        if ($failed > 0) {
            $this->error("Archived contacts not removed: {$failed}");
            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function relativePath(string $path): string
    {
        $path = ltrim(str_replace('\\', '/', $path), '/');

        if ($path === '' || $path === '.' || in_array('..', explode('/', $path), true)
            || preg_match('/^[a-z][a-z0-9+.-]*:/i', $path)) {
            throw new RuntimeException('Invalid archived contact file path.');
        }

        return $path;
    }

    private function isStillReferenced(string $path, int $contactId): bool
    {
        $variants = [$path, '/'.$path, str_replace('/', '\\', $path), '\\'.str_replace('/', '\\', $path)];
        $references = [
            'archived_contact_files' => 'file',
            'billings' => 'file',
            'agreements' => 'file',
            'documents' => 'file',
            'supplier_invoices' => 'file',
            'payouts' => 'image',
        ];

        foreach ($references as $table => $column) {
            $query = DB::table($table)->whereIn($column, $variants);
            if ($table === 'archived_contact_files') {
                $query->where('archived_contact_id', '!=', $contactId);
            }
            if ($query->exists()) {
                return true;
            }
        }

        return false;
    }
}

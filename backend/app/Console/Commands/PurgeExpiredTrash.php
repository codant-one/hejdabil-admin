<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

use Carbon\Carbon;

use App\Services\TrashService;

class PurgeExpiredTrash extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'trash:purge-expired
                            {--days=30 : Days a record has to be in the trash}
                            {--dry-run : Only show what would happen, without changing anything}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Remove the records that have been in the trash for too long';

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
    public function handle(TrashService $trash)
    {
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        // A wrong value must never be read as zero, which would empty the whole trash
        if ($days === false) {
            $this->error('The --days option must be a whole number of at least 1.');

            return self::FAILURE;
        }

        $entries = $trash->expiredEntries(Carbon::now()->subDays($days));

        if ($entries->isEmpty()) {
            $this->info("No records have been in the trash for {$days} days or more.");

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->printPreview($trash, $entries);

            return self::SUCCESS;
        }

        $result = $trash->removeEntries($entries, automatic: true);

        $this->printSummary($result['removed'], $result['kept']);

        return self::SUCCESS;
    }

    private function printPreview(TrashService $trash, Collection $entries): void
    {
        $rows = $entries->map(function ($activity) use ($trash) {
            $item = $trash->findTrashedItem($activity);
            $blockingTables = $trash->blockingTables($activity, $item);

            return [
                $activity->id,
                $activity->entity_type,
                $activity->title,
                $item->{$item->getDeletedAtColumn()}->format('Y-m-d'),
                match (true) {
                    $trash->keepsRecord($activity) => 'Hide entry, keep record',
                    !empty($blockingTables) => 'Blocked by: '.implode(', ', $blockingTables),
                    default => 'Delete permanently',
                },
            ];
        });

        $this->table(['Activity', 'Module', 'Title', 'Deleted', 'Result'], $rows->all());
        $this->info('Dry run: nothing was changed.');
    }

    private function printSummary(int $removedCount, Collection $kept): void
    {
        $this->info("Trash entries removed: {$removedCount}");

        if ($kept->isNotEmpty()) {
            $this->warn("Entries still in the trash (in use or failed): {$kept->count()}");

            Log::info('Expired trash entries could not be removed', [
                'activity_ids' => $kept->pluck('id')->all(),
            ]);
        }
    }
}

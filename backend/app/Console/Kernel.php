<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Artisan; 

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        $schedule->command('billings:update-state')
                 ->daily()
                 ->at('00:00');

        $schedule->command('notifications:send')
                 ->everyMinute()
                 ->withoutOverlapping();

        $schedule->command('reminders:delete --hours=24')
                 ->hourly();

        $schedule->command('supplier:generate-billing')
                 ->daily()
                 ->at('00:00')
                 ->after(function () {
                    Artisan::call('suppliers:update-plan-date');
                 })
                 ->withoutOverlapping();

        $schedule->command('suppliers:cancel-plan')
                 ->daily()
                 ->at('00:00');

        $schedule->command('device-tokens:prune --days=30')
                 ->daily()
                 ->at('00:00');

        $schedule->command('push-tokens:prune --days=60')
                 ->daily()
                 ->at('00:00');

        $schedule->command('alerts:generate')
                 ->daily()
                 ->at('00:00');

        $schedule->command('suppliers:delete-account')
                 ->daily()
                 ->at('00:00');
                 
        $schedule->command('reminders:send')
                 ->daily()
                 ->at('00:00')
                 ->withoutOverlapping();

        $schedule->command('trash:purge-expired --days=30')
                 ->daily()
                 ->at('00:00')
                 ->withoutOverlapping();

        $schedule->command('suppliers:delete-account')
                 ->daily()
                 ->at('00:00')
                 ->withoutOverlapping();

        $schedule->command('archived-contacts:purge-expired')
                 ->daily()
                 ->at('00:00')
                 ->withoutOverlapping();

    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}

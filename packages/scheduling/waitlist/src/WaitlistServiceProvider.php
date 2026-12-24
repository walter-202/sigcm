<?php

declare(strict_types=1);

namespace Walter\Waitlist;

use Illuminate\Console\Scheduling\Schedule;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Walter\Waitlist\Console\ProcessWaitlistCommand;
use Walter\Waitlist\Contracts\SlotAvailabilityChecker;
use Walter\Waitlist\Services\WaitlistService;
use Walter\Waitlist\Support\AlwaysAvailableChecker;

final class WaitlistServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('waitlist')
            ->hasConfigFile('waitlist')
            ->hasTranslations()
            ->hasMigrations([
                '0001_01_01_000001_create_waitlist_entries_table',
            ])
            ->hasCommand(ProcessWaitlistCommand::class);
    }

    public function packageRegistered(): void
    {
        $this->app->bindIf(SlotAvailabilityChecker::class, AlwaysAvailableChecker::class);
        $this->app->singleton(WaitlistService::class);
    }

    public function packageBooted(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ((bool) config('waitlist.schedule.enabled', false)) {
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                $schedule->command('waitlist:process')
                    ->everyMinute()
                    ->withoutOverlapping()
                    ->name('waitlist-process');
            });
        }
    }
}

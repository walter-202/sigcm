<?php

declare(strict_types=1);

namespace BookingSlots\Filament;

use BookingSlots\Core\Contracts\ConflictDetector;
use BookingSlots\Core\Contracts\NeverConflicts;
use BookingSlots\Core\Services\AvailabilityEngine;
use BookingSlots\Core\Services\DurationResolver;
use BookingSlots\Filament\Support\LaravelClock;
use Psr\Clock\ClockInterface;
use Spatie\LaravelPackageTools\Commands\InstallCommand;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class BookingSlotsFilamentServiceProvider extends PackageServiceProvider
{
    public static string $name = 'booking-slots';

    public function configurePackage(Package $package): void
    {
        $package->name(static::$name)
            ->hasConfigFile()
            ->hasTranslations()
            ->hasViews(static::$name)
            ->hasMigration('create_booking_slots_tables')
            ->hasInstallCommand(function (InstallCommand $command): void {
                $command->publishConfigFile()->publishMigrations()->askToRunMigrations();
            });
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(AvailabilityEngine::class);
        $this->app->singleton(DurationResolver::class);
        // La app sobrescribe estos dos si quiere (p. ej. el detector de EXCLUDE gist de PostgreSQL).
        $this->app->bindIf(ClockInterface::class, LaravelClock::class);
        $this->app->bindIf(ConflictDetector::class, NeverConflicts::class);
        // ScheduleProvider, HolidayProvider y OccupancyProvider los registra cada app: son sus tablas.
    }
}

<?php

declare(strict_types=1);

namespace BookingSlots\Filament;

use BookingSlots\Core\Contracts\ConflictDetector;
use BookingSlots\Core\Contracts\HolidayProvider;
use BookingSlots\Core\Contracts\NeverConflicts;
use BookingSlots\Core\Contracts\OccupancyProvider;
use BookingSlots\Core\Contracts\ScheduleProvider;
use BookingSlots\Core\Services\AvailabilityEngine;
use BookingSlots\Core\Services\DurationResolver;
use BookingSlots\Filament\Support\ConfiguredModels;
use BookingSlots\Filament\Support\LaravelClock;
use Filament\Support\Assets\Css;
use Filament\Support\Facades\FilamentAsset;
use Psr\Clock\ClockInterface;
use RuntimeException;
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
                $command
                    ->startWith(function (InstallCommand $command): void {
                        $command->info(__('booking-slots::booking.install.intro'));
                    })
                    ->publishConfigFile()
                    ->publishMigrations()
                    ->askToRunMigrations()
                    ->endWith(function (InstallCommand $command): void {
                        $command->info(__('booking-slots::booking.install.done'));
                    });
            });
    }

    public function packageBooted(): void
    {
        FilamentAsset::register([
            Css::make('booking-slots', __DIR__.'/../resources/css/slot-picker.css'),
        ], package: static::$name);
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(AvailabilityEngine::class);
        $this->app->singleton(DurationResolver::class);
        $this->app->bindIf(ClockInterface::class, LaravelClock::class);

        // La app sobrescribe estos dos con sus tablas y su detector (EXCLUDE gist de PostgreSQL).
        $this->app->bindIf(ConflictDetector::class, NeverConflicts::class);

        // Providers Eloquent opcionales: si la app no enlaza los suyos, funcionan las tablas genéricas.
        $this->app->bindIf(ScheduleProvider::class, fn (): Providers\EloquentScheduleProvider => new Providers\EloquentScheduleProvider(
            ConfiguredModels::schedule(),
        ));

        $this->app->bindIf(HolidayProvider::class, fn (): Providers\EloquentHolidayProvider => new Providers\EloquentHolidayProvider(
            ConfiguredModels::exception(),
        ));

        // La ocupación es de la app: el paquete no sabe qué estados bloquean la agenda.
        if (! $this->app->bound(OccupancyProvider::class)) {
            $this->app->bind(OccupancyProvider::class, static function (): OccupancyProvider {
                throw new RuntimeException(
                    'Enlaza '.OccupancyProvider::class.' en tu aplicación para usar la agenda (normalmente sobre tus citas).',
                );
            });
        }
    }
}

# booking-slots/filament

Plugin de **Filament v5** para agenda y selección de turnos, sobre `booking-slots/core`.
Requiere PHP 8.3+, Laravel 12/13, Filament ^5.12.1.

## Instalación
```bash
composer require booking-slots/filament
php artisan booking-slots:install   # config + migración opcional
```

## Registro en el panel
```php
->plugin(
    BookingSlotsPlugin::make()
        ->defaultSlotDuration(30)
        ->allowedDurations([15, 30, 45])
        ->timezone(fn () => auth()->user()?->sede?->timezone ?? 'America/La_Paz')
        ->tenantResolver(fn () => Filament::getTenant()?->getKey() ?? session('sede_id')),
)
```

## Adaptadores que pone cada app
```php
// AppServiceProvider::register()
$this->app->bind(ScheduleProvider::class, EloquentDoctorSchedules::class);
$this->app->bind(HolidayProvider::class, EloquentHolidays::class);
$this->app->bind(OccupancyProvider::class, EloquentAppointmentsOccupancy::class);
$this->app->bind(ConflictDetector::class, PostgresExclusionViolation::class); // opcional
```

## Campo
```php
SlotPicker::make('starts_at')
    ->resource(fn (Get $get) => $get('doctor_id'))
    ->date(fn (Get $get) => $get('date'))
    ->duration(fn (Get $get) => Service::find($get('service_id'))?->duration_minutes)
    ->ignoreBooking(fn (?Appointment $record) => $record?->getKey());
```

## Pruebas
`composer test` (Pest 4 + Testbench), `composer analyse` (Larastan nivel 8), `composer lint` (Pint).

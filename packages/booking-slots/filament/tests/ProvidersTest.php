<?php

declare(strict_types=1);

use BookingSlots\Core\Contracts\HolidayProvider;
use BookingSlots\Core\Contracts\ScheduleProvider;
use BookingSlots\Filament\Models\ResourceSchedule;
use BookingSlots\Filament\Models\ScheduleException;
use BookingSlots\Filament\Providers\EloquentHolidayProvider;
use BookingSlots\Filament\Providers\EloquentScheduleProvider;

it('entrega los horarios del recurso y del ámbito, incluidos los globales', function (): void {
    ResourceSchedule::create([
        'resource_type' => 'doctor', 'resource_id' => 7, 'scope_type' => 'site', 'scope_id' => 1,
        'day_of_week' => 1, 'start_time' => '08:00', 'end_time' => '12:00', 'capacity' => 1,
    ]);

    ResourceSchedule::create([
        'resource_type' => 'doctor', 'resource_id' => 7, 'scope_type' => null, 'scope_id' => null,
        'day_of_week' => 2, 'start_time' => '14:00', 'end_time' => '18:00', 'slot_minutes' => 45,
    ]);

    // Otro médico y otra sede no deben aparecer.
    ResourceSchedule::create([
        'resource_type' => 'doctor', 'resource_id' => 8, 'scope_type' => 'site', 'scope_id' => 1,
        'day_of_week' => 1, 'start_time' => '08:00', 'end_time' => '12:00',
    ]);

    ResourceSchedule::create([
        'resource_type' => 'doctor', 'resource_id' => 7, 'scope_type' => 'site', 'scope_id' => 2,
        'day_of_week' => 1, 'start_time' => '09:00', 'end_time' => '10:00',
    ]);

    $rules = app(ScheduleProvider::class)->rulesFor(7, 1);

    expect($rules)->toHaveCount(2)
        ->and($rules[0]->dayOfWeek)->toBe(1)
        ->and($rules[0]->startTime)->toBe('08:00')
        ->and($rules[0]->scopeId)->toBe(1)
        ->and($rules[1]->dayOfWeek)->toBe(2)
        ->and($rules[1]->slotMinutes)->toBe(45)
        // El horario global se entrega con el ámbito consultado para que el motor lo aplique.
        ->and($rules[1]->scopeId)->toBe(1);
});

it('entrega solo las excepciones que tocan el rango y las convierte al contrato', function (): void {
    ScheduleException::create([
        'scope_level' => ScheduleException::SCOPE_GLOBAL,
        'kind' => 'closed',
        'starts_on' => '2027-01-01',
        'reason' => 'Año Nuevo',
    ]);

    ScheduleException::create([
        'scope_level' => ScheduleException::SCOPE_SCOPE, 'scope_type' => 'site', 'scope_id' => 3,
        'kind' => 'closed',
        'starts_on' => '2027-01-10', 'ends_on' => '2027-01-12',
        'starts_at' => '08:00', 'ends_at' => '10:00',
        'reason' => 'Cierre parcial',
    ]);

    ScheduleException::create([
        'scope_level' => ScheduleException::SCOPE_RESOURCE, 'resource_type' => 'doctor', 'resource_id' => 4,
        'kind' => 'extra_opening',
        'starts_on' => '2027-01-15',
        'starts_at' => '18:00', 'ends_at' => '20:00',
    ]);

    ScheduleException::create([
        'scope_level' => ScheduleException::SCOPE_GLOBAL,
        'kind' => 'closed',
        'starts_on' => '2027-03-01',
    ]);

    $exceptions = app(HolidayProvider::class)->between('2027-01-11', '2027-01-11');

    expect($exceptions)->toHaveCount(1)
        ->and($exceptions[0]->date)->toBe('2027-01-10')
        ->and($exceptions[0]->dateTo)->toBe('2027-01-12')
        ->and($exceptions[0]->startTime)->toBe('08:00')
        ->and($exceptions[0]->endTime)->toBe('10:00');
});

it('permite sustituir los providers Eloquent por los de la aplicación', function (): void {
    expect(app(ScheduleProvider::class))->toBeInstanceOf(EloquentScheduleProvider::class)
        ->and(app(HolidayProvider::class))->toBeInstanceOf(EloquentHolidayProvider::class);
});

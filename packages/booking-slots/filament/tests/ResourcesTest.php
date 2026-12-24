<?php

declare(strict_types=1);

use BookingSlots\Core\Enums\ExceptionKind;
use BookingSlots\Filament\Models\ResourceSchedule;
use BookingSlots\Filament\Models\ScheduleException;
use BookingSlots\Filament\Resources\ScheduleExceptionResource\Pages\CreateScheduleException;
use BookingSlots\Filament\Resources\ScheduleExceptionResource\Pages\ListScheduleExceptions;
use BookingSlots\Filament\Resources\ScheduleResource\Pages\CreateSchedule;
use BookingSlots\Filament\Resources\ScheduleResource\Pages\EditSchedule;
use BookingSlots\Filament\Resources\ScheduleResource\Pages\ListSchedules;
use BookingSlots\Filament\Tests\Fixtures\User;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(User::create(['name' => 'Recepción', 'email' => 'recepcion@example.com', 'password' => bin2hex(random_bytes(24))]));
});

it('lista los horarios', function (): void {
    ResourceSchedule::create([
        'resource_type' => 'doctor', 'resource_id' => 7, 'scope_type' => 'site', 'scope_id' => 1,
        'day_of_week' => 3, 'start_time' => '08:00', 'end_time' => '12:00',
    ]);

    Livewire::test(ListSchedules::class)
        ->assertOk()
        ->assertCanSeeTableRecords(ResourceSchedule::all());
});

it('crea un horario desde el recurso con los campos del paquete', function (): void {
    Livewire::test(CreateSchedule::class)
        ->fillForm([
            'resource_type' => 'doctor',
            'resource_id' => 7,
            'scope_type' => 'site',
            'scope_id' => 1,
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '12:00',
            'capacity' => 1,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(ResourceSchedule::count())->toBe(1)
        ->and(ResourceSchedule::first()->start_time)->toBe('08:00')
        ->and(ResourceSchedule::first()->day_of_week)->toBe(1);
});

it('edita un horario', function (): void {
    $schedule = ResourceSchedule::create([
        'resource_type' => 'doctor', 'resource_id' => 7, 'scope_type' => 'site', 'scope_id' => 1,
        'day_of_week' => 1, 'start_time' => '08:00', 'end_time' => '12:00',
    ]);

    Livewire::test(EditSchedule::class, ['record' => $schedule->getRouteKey()])
        ->assertFormSet(['start_time' => '08:00'])
        ->fillForm(['end_time' => '13:00'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($schedule->refresh()->end_time)->toBe('13:00');
});

it('rechaza una hora de fin anterior a la de inicio', function (): void {
    Livewire::test(CreateSchedule::class)
        ->fillForm([
            'resource_type' => 'doctor',
            'resource_id' => 7,
            'day_of_week' => 1,
            'start_time' => '12:00',
            'end_time' => '08:00',
            'capacity' => 1,
        ])
        ->call('create')
        ->assertHasFormErrors(['end_time']);
});

it('crea un feriado global de todo el día', function (): void {
    Livewire::test(CreateScheduleException::class)
        ->fillForm([
            'kind' => ExceptionKind::Closed->value,
            'scope_level' => ScheduleException::SCOPE_GLOBAL,
            'starts_on' => '2027-01-01',
            'reason' => 'Año Nuevo',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $exception = ScheduleException::first();

    expect($exception)->not->toBeNull()
        ->and($exception->scope_level)->toBe(ScheduleException::SCOPE_GLOBAL)
        ->and($exception->kind)->toBe(ExceptionKind::Closed);
});

it('exige horario en una atención extra', function (): void {
    Livewire::test(CreateScheduleException::class)
        ->fillForm([
            'kind' => ExceptionKind::ExtraOpening->value,
            'scope_level' => ScheduleException::SCOPE_GLOBAL,
            'starts_on' => '2027-01-16',
        ])
        ->call('create')
        ->assertHasFormErrors(['starts_at', 'ends_at']);
});

it('lista los feriados con su tipo', function (): void {
    ScheduleException::create([
        'scope_level' => ScheduleException::SCOPE_GLOBAL,
        'kind' => 'closed',
        'starts_on' => '2027-01-01',
        'reason' => 'Año Nuevo',
    ]);

    Livewire::test(ListScheduleExceptions::class)
        ->assertOk()
        ->assertCanSeeTableRecords(ScheduleException::all())
        ->assertSee('Año Nuevo');
});

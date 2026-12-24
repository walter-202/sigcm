<?php

declare(strict_types=1);

use BookingSlots\Core\ValueObjects\TimeRange;
use BookingSlots\Filament\Forms\Components\SlotPicker;
use BookingSlots\Filament\Models\ResourceSchedule;
use BookingSlots\Filament\Tests\Fixtures\SlotPickerForm;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-11 06:00', 'America/La_Paz'));

    ResourceSchedule::create([
        'resource_type' => 'doctor',
        'resource_id' => 7,
        'scope_type' => 'site',
        'scope_id' => 1,
        'day_of_week' => 1,
        'start_time' => '08:00',
        'end_time' => '10:00',
        'capacity' => 1,
    ]);
});

it('muestra los slots del día en la zona del panel y guarda el inicio en UTC', function (): void {
    Livewire::test(SlotPickerForm::class)
        ->set('data.date', '2027-01-11')
        ->assertSee('08:00')
        ->assertSee('09:30')
        ->set('data.starts_at', '2027-01-11T12:00:00Z')
        ->assertSet('data.starts_at', '2027-01-11T12:00:00Z');
});

it('deshabilita los slots ocupados y los rechaza en el servidor', function (): void {
    // 09:00–09:30 de La Paz (UTC-4) ya está tomado.
    $this->occupancy->occupy(new TimeRange(
        CarbonImmutable::parse('2027-01-11T13:00:00Z'),
        CarbonImmutable::parse('2027-01-11T13:30:00Z'),
    ));

    Livewire::test(SlotPickerForm::class)
        ->set('data.date', '2027-01-11')
        ->assertSeeHtml('data-slot-status="full"')
        ->assertSeeHtml('aria-disabled="true"')
        ->set('data.starts_at', '2027-01-11T13:00:00Z')
        ->call('save')
        ->assertHasErrors(['data.starts_at']);
});

it('rechaza un horario fuera de la agenda con un mensaje en español', function (): void {
    Livewire::test(SlotPickerForm::class)
        ->set('data.date', '2027-01-11')
        ->set('data.starts_at', '2027-01-11T16:00:00Z')
        ->call('save')
        ->assertHasErrors(['data.starts_at']);
    expect(Livewire::test(SlotPickerForm::class)
        ->set('data.date', '2027-01-11')
        ->set('data.starts_at', '2027-01-11T16:00:00Z')
        ->call('save')
        ->errors()
        ->first('data.starts_at'))->toContain('fuera de la agenda');
});

it('acepta un slot libre', function (): void {
    Livewire::test(SlotPickerForm::class)
        ->set('data.date', '2027-01-11')
        ->set('data.starts_at', '2027-01-11T12:30:00Z')
        ->call('save')
        ->assertHasNoErrors();
});

it('sugiere el próximo horario libre cuando el elegido se ocupa', function (): void {
    $this->occupancy->occupy(new TimeRange(
        CarbonImmutable::parse('2027-01-11T12:00:00Z'),
        CarbonImmutable::parse('2027-01-11T12:30:00Z'),
    ));

    Livewire::test(SlotPickerForm::class)
        ->set('data.date', '2027-01-11')
        ->set('data.starts_at', '2027-01-11T12:00:00Z')
        ->call('save')
        ->assertHasErrors(['data.starts_at'])
        ->assertSee('Próximos horarios libres')
        ->assertSeeHtml('wire:click="callSchemaComponentMethod(\'form.starts_at\', \'selectSlot\'');
});

it('no deja elegir un horario sugerido que ya no está libre', function (): void {
    $component = Livewire::test(SlotPickerForm::class)
        ->set('data.date', '2027-01-13');

    $field = $component->instance()->getSchema('form')->getComponentByStatePath('data.starts_at', withAbsoluteStatePath: true);

    expect($field)->toBeInstanceOf(SlotPicker::class);

    $field->selectSlot('2027-01-13T12:00:00Z');

    expect($component->get('data.starts_at'))->toBeNull();
});

it('resuelve la duración del servicio antes que la del campo', function (): void {
    $service = new class
    {
        public int $duration_minutes = 45;
    };

    $withService = SlotPicker::make('starts_at')
        ->resource(7)
        ->durationService(fn (): object => $service)
        ->duration(30);

    $withoutService = SlotPicker::make('starts_at')->resource(7)->duration(30);

    expect($withService->getDurationMinutes())->toBe(45)
        ->and($withoutService->getDurationMinutes())->toBe(30);
});

it('explica que falta el recurso en lugar de mostrar una grilla vacía', function (): void {
    Livewire::test(SlotPickerForm::class)
        ->set('data.doctor_id', null)
        ->set('data.date', '2027-01-11')
        ->assertSee('Elige primero el profesional o servicio.');
});

it('dibuja la grilla con roles accesibles y un solo tabulador por grilla', function (): void {
    Livewire::test(SlotPickerForm::class)
        ->set('data.date', '2027-01-11')
        ->assertSeeHtml('role="radiogroup"')
        ->assertSeeHtml('role="radio"')
        ->assertSeeHtml('aria-checked="false"')
        ->assertSeeHtml('tabindex="0"');
});

it('usa la configuración del panel para zona horaria y duración', function (): void {
    $field = SlotPicker::make('starts_at')->resource(7);

    expect($field->getSlotTimezone())->toBe('America/La_Paz')
        ->and($field->getDurationMinutes())->toBe(30);
});

it('permite fijar la fecha sin un campo de fecha en el formulario', function (): void {
    $field = SlotPicker::make('starts_at')->resource(7)->date('2027-01-11');

    expect($field->hasDateField())->toBeFalse()
        ->and($field->getSelectedDate())->toBe('2027-01-11');
});

it('rechaza el turno seleccionado si se borra el recurso o la fecha antes de guardar', function (string $field): void {
    Livewire::test(SlotPickerForm::class)
        ->set('data.date', '2027-01-11')
        ->set('data.starts_at', '2027-01-11T12:00:00Z')
        ->set('data.'.$field, null)
        ->call('save')
        ->assertHasErrors(['data.starts_at']);
})->with(['doctor_id', 'date']);

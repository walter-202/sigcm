<?php

declare(strict_types=1);

namespace Tests\Feature\Calendario\Concerns;

use App\Filament\Widgets\AgendaCalendarWidget;
use App\Models\Appointment;
use Carbon\CarbonImmutable;
use Guava\Calendar\Enums\Context;
use Illuminate\Support\Collection;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * Utilidades comunes de las pruebas del calendario de agenda.
 *
 * El calendario recibe del navegador exactamente el evento que él mismo emitió,
 * incluida la firma HMAC que valida `InteractsWithEventRecord`; por eso las
 * pruebas obtienen el evento desde `getEventsJs()` en lugar de fabricarlo.
 */
trait InteractsWithAgendaCalendar
{
    /**
     * @return array<string, mixed>
     */
    protected function fetchRange(string $start = '2026-11-25', string $end = '2026-12-31'): array
    {
        return [
            'startStr' => "{$start}T00:00:00-04:00",
            'endStr' => "{$end}T23:59:59-04:00",
            'tzOffset' => 240,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function calendarViewPayload(string $start = '2026-12-21', string $end = '2026-12-28'): array
    {
        return [
            'type' => 'timeGridWeek',
            'title' => '21 – 27 dic 2026',
            'currentStart' => "{$start}T00:00:00-04:00",
            'currentEnd' => "{$end}T00:00:00-04:00",
            'activeStart' => "{$start}T00:00:00-04:00",
            'activeEnd' => "{$end}T00:00:00-04:00",
        ];
    }

    protected function mountCalendar(): Testable
    {
        return Livewire::test(AgendaCalendarWidget::class);
    }

    /**
     * Evento tal como lo serializa el widget para el navegador (con firma válida).
     *
     * @return array<string, mixed>
     */
    protected function eventPayload(Testable $calendar, int|string $appointmentId): array
    {
        $event = $this->findEventPayload($calendar, $appointmentId);

        $this->assertNotNull($event, "La cita #{$appointmentId} no llegó al calendario.");

        return $event;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function findEventPayload(Testable $calendar, int|string $appointmentId): ?array
    {
        /** @var AgendaCalendarWidget $widget */
        $widget = $calendar->instance();

        return collect($widget->getEventsJs($this->fetchRange()))
            ->first(fn (array $event): bool => (string) data_get($event, 'extendedProps.key') === (string) $appointmentId);
    }

    /**
     * Simula el arrastre: el navegador envía el evento movido y el evento original.
     *
     * `EventDropInfo` reconstruye la hora con `utc_to_user_local_time()`, que espera
     * el instante en UTC tal como lo serializa JSON.stringify desde el `Date` del
     * navegador, más el `-getTimezoneOffset()` real de La Paz (−240).
     *
     * @param  array<string, mixed>  $event
     */
    protected function dropPayload(array $event, string $newStart, string $newEnd): array
    {
        $oldEvent = $event;

        $moved = $event;
        $moved['start'] = $this->browserInstant($newStart);
        $moved['end'] = $this->browserInstant($newEnd);

        return [
            'event' => $moved,
            'oldEvent' => $oldEvent,
            'oldResource' => null,
            'newResource' => null,
            'delta' => ['days' => 0, 'milliseconds' => 0],
            'view' => $this->calendarViewPayload(),
            'tzOffset' => $this->browserTimezoneOffset(),
        ];
    }

    /**
     * Simula el redimensionamiento desde el borde inferior del evento.
     *
     * @param  array<string, mixed>  $event
     */
    protected function resizePayload(array $event, string $newEnd): array
    {
        $resized = $event;
        $resized['end'] = $this->browserInstant($newEnd);

        return [
            'event' => $resized,
            'oldEvent' => $event,
            'endDelta' => ['days' => 0, 'milliseconds' => 0],
            'view' => $this->calendarViewPayload(),
            'tzOffset' => $this->browserTimezoneOffset(),
        ];
    }

    /**
     * Instante UTC tal como lo envía el evento JS del navegador.
     */
    protected function browserInstant(string $localDateTime): string
    {
        return CarbonImmutable::parse($localDateTime, 'America/La_Paz')
            ->utc()
            ->toIso8601String();
    }

    /**
     * `-new Date().getTimezoneOffset()` para un navegador en America/La_Paz (UTC−4).
     */
    protected function browserTimezoneOffset(): int
    {
        return -240;
    }

    /**
     * Menú contextual completo, ya evaluado, para la cita indicada.
     *
     * @return Collection<int, string>
     */
    protected function contextMenu(Testable $calendar, int|string $appointmentId): Collection
    {
        /** @var AgendaCalendarWidget $widget */
        $widget = $calendar->instance();

        return $widget->getContextMenuActionsUsing(Context::EventClick, [
            'event' => $this->eventPayload($calendar, $appointmentId),
            'view' => $this->calendarViewPayload(),
            'tzOffset' => 240,
        ]);
    }

    protected function appointmentAt(
        string $startsAt,
        string $endsAt,
        array $attributes = [],
    ): Appointment {
        return Appointment::factory()->create([
            'patient_id' => 1,
            'doctor_id' => 1,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'reason' => 'Cita de prueba del calendario',
            ...$attributes,
        ]);
    }
}

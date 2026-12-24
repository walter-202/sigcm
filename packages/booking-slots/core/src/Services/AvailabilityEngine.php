<?php

declare(strict_types=1);

namespace BookingSlots\Core\Services;

use BookingSlots\Core\Data\AvailabilityQuery;
use BookingSlots\Core\Data\ScheduleException;
use BookingSlots\Core\Data\ScheduleRule;
use BookingSlots\Core\Data\Slot;
use BookingSlots\Core\Enums\ExceptionKind;
use BookingSlots\Core\Enums\SlotStatus;
use BookingSlots\Core\ValueObjects\TimeRange;
use Carbon\CarbonImmutable;

/**
 * Función pura: horarios + excepciones + ocupación + "ahora" => slots del día.
 *  1. Ventanas = horarios vigentes del recurso en el ámbito + atenciones extra; las solapadas se fusionan.
 *  2. La grilla avanza de duración en duración desde el inicio de cada ventana; el slot debe caber completo.
 *  3. Cierres (día completo o parcial) eliminan los slots que tocan.
 *  4. Full = turnos que se solapan >= capacidad (intervalo [)).
 *  5. Past = empieza antes de ahora + anticipación mínima.
 */
final class AvailabilityEngine
{
    /**
     * @param  list<ScheduleRule>  $rules
     * @param  list<ScheduleException>  $exceptions
     * @param  list<TimeRange>  $occupied
     * @return list<Slot>
     */
    public function slotsFor(AvailabilityQuery $query, array $rules, array $exceptions, array $occupied, CarbonImmutable $now): array
    {
        $isoDay = TimeRange::localDateTime($query->date, '00:00', $query->timezone)->dayOfWeekIso;

        $applicable = array_values(array_filter(
            $exceptions,
            static fn (ScheduleException $e): bool => $e->appliesTo($query->resourceId, $query->scopeId, $query->date),
        ));

        foreach ($applicable as $exception) {
            if ($exception->kind === ExceptionKind::Closed && $exception->isAllDay()) {
                return [];
            }
        }

        /** @var list<array{0: TimeRange, 1: int}> $windows */
        $windows = [];

        foreach ($rules as $rule) {
            if ($rule->resourceId === $query->resourceId && $rule->scopeId === $query->scopeId && $rule->appliesOn($query->date, $isoDay)) {
                $windows[] = [TimeRange::fromLocal($query->date, $rule->startTime, $rule->endTime, $query->timezone), $rule->capacity];
            }
        }

        $closures = [];

        foreach ($applicable as $exception) {
            if ($exception->isAllDay()) {
                continue;
            }

            $range = TimeRange::fromLocal($query->date, (string) $exception->startTime, (string) $exception->endTime, $query->timezone);

            if ($exception->kind === ExceptionKind::ExtraOpening) {
                $windows[] = [$range, 1];
            } else {
                $closures[] = $range;
            }
        }

        $threshold = $now->utc()->addMinutes($query->minLeadMinutes);
        $slots = [];

        foreach ($this->merge($windows) as [$window, $capacity]) {
            $cursor = $window->start;

            while ($cursor->addMinutes($query->durationMinutes)->lessThanOrEqualTo($window->end)) {
                $candidate = new TimeRange($cursor, $cursor->addMinutes($query->durationMinutes));
                $cursor = $candidate->end;

                if ($this->countOverlaps($candidate, $closures) > 0) {
                    continue;
                }

                $slots[] = $this->assess($candidate, $occupied, $threshold, $capacity);
            }
        }

        return $slots;
    }

    /**
     * Evalúa también turnos existentes que no empiezan en la grilla del día.
     * El anfitrión valida la apertura y pasa el primer instante admisible.
     *
     * @param  list<TimeRange>  $occupied
     */
    public function assess(TimeRange $candidate, array $occupied, CarbonImmutable $threshold, int $capacity = 1): Slot
    {
        $taken = $this->countOverlaps($candidate, $occupied);
        $status = match (true) {
            $candidate->start->lessThan($threshold) => SlotStatus::Past,
            $taken >= $capacity => SlotStatus::Full,
            default => SlotStatus::Available,
        };

        return new Slot($candidate, $status, $capacity, $taken);
    }

    /**
     * @param  list<array{0: TimeRange, 1: int}>  $windows
     * @return list<array{0: TimeRange, 1: int}>
     */
    private function merge(array $windows): array
    {
        usort($windows, static fn (array $a, array $b): int => $a[0]->start <=> $b[0]->start);

        $merged = [];

        foreach ($windows as [$range, $capacity]) {
            $lastKey = array_key_last($merged);

            if ($lastKey !== null && $range->start->lessThanOrEqualTo($merged[$lastKey][0]->end)) {
                [$last, $lastCapacity] = $merged[$lastKey];
                $merged[$lastKey] = [new TimeRange($last->start, $range->end->max($last->end)), max($capacity, $lastCapacity)];

                continue;
            }

            $merged[] = [$range, $capacity];
        }

        return $merged;
    }

    /** @param list<TimeRange> $ranges */
    private function countOverlaps(TimeRange $candidate, array $ranges): int
    {
        $count = 0;

        foreach ($ranges as $range) {
            if ($candidate->overlaps($range)) {
                $count++;
            }
        }

        return $count;
    }
}

<?php

declare(strict_types=1);

namespace BookingSlots\Core\Services;

use BookingSlots\Core\Contracts\HolidayProvider;
use BookingSlots\Core\Contracts\OccupancyProvider;
use BookingSlots\Core\Contracts\ScheduleProvider;
use BookingSlots\Core\Data\AvailabilityQuery;
use BookingSlots\Core\Data\Slot;
use BookingSlots\Core\Exceptions\SlotNotAvailable;
use BookingSlots\Core\ValueObjects\TimeRange;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

final class SlotFinder
{
    public function __construct(
        private readonly ScheduleProvider $schedules,
        private readonly HolidayProvider $holidays,
        private readonly OccupancyProvider $occupancy,
        private readonly ClockInterface $clock,
        private readonly AvailabilityEngine $engine = new AvailabilityEngine,
    ) {}

    /** @return list<Slot> */
    public function slots(AvailabilityQuery $query, int|string|null $ignoreBookingId = null): array
    {
        $dayStart = TimeRange::localDateTime($query->date, '00:00', $query->timezone);

        return $this->engine->slotsFor(
            $query,
            $this->schedules->rulesFor($query->resourceId, $query->scopeId),
            $this->holidays->between($query->date, $query->date),
            $this->occupancy->occupied($query->resourceId, $query->scopeId, new TimeRange($dayStart, $dayStart->addDay()), $ignoreBookingId),
            CarbonImmutable::instance($this->clock->now()),
        );
    }

    /** @return list<Slot> */
    public function available(AvailabilityQuery $query, int|string|null $ignoreBookingId = null): array
    {
        return array_values(array_filter($this->slots($query, $ignoreBookingId), static fn (Slot $s): bool => $s->isBookable()));
    }

    /** @return list<Slot> */
    public function nextAvailable(AvailabilityQuery $query, int $limit = 3, int $maxDays = 14, int|string|null $ignoreBookingId = null): array
    {
        $found = [];
        $date = TimeRange::localDateTime($query->date, '00:00', $query->timezone);

        for ($i = 0; $i < $maxDays && count($found) < $limit; $i++) {
            foreach ($this->available($query->forDate($date->addDays($i)->format('Y-m-d')), $ignoreBookingId) as $slot) {
                $found[] = $slot;

                if (count($found) === $limit) {
                    break;
                }
            }
        }

        return $found;
    }

    public function assertBookable(AvailabilityQuery $query, CarbonImmutable $start, int|string|null $ignoreBookingId = null): Slot
    {
        $requested = new TimeRange($start, $start->addMinutes($query->durationMinutes));

        foreach ($this->slots($query, $ignoreBookingId) as $slot) {
            if ($slot->range->equals($requested)) {
                if ($slot->isBookable()) {
                    return $slot;
                }

                throw SlotNotAvailable::withSuggestions('El horario elegido ya no está disponible.', $this->nextAvailable($query, ignoreBookingId: $ignoreBookingId), $query->timezone);
            }
        }

        throw SlotNotAvailable::withSuggestions('El horario elegido está fuera de la agenda.', $this->nextAvailable($query, ignoreBookingId: $ignoreBookingId), $query->timezone);
    }
}

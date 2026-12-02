<?php

declare(strict_types=1);

namespace BookingSlots\Core\Testing;

use BookingSlots\Core\Contracts\HolidayProvider;
use BookingSlots\Core\Data\ScheduleException;

final class InMemoryHolidayProvider implements HolidayProvider
{
    /** @param list<ScheduleException> $exceptions */
    public function __construct(private array $exceptions = []) {}

    public function between(string $fromDate, string $toDate): array
    {
        return array_values(array_filter($this->exceptions, fn (ScheduleException $e): bool => $e->date <= $toDate && $e->dateTo >= $fromDate));
    }
}

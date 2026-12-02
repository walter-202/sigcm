<?php

declare(strict_types=1);

namespace BookingSlots\Core\Contracts;

use BookingSlots\Core\Data\ScheduleException;

/** Feriados, ausencias y atenciones extra que tocan el rango de fechas (inclusive). */
interface HolidayProvider
{
    /** @return list<ScheduleException> */
    public function between(string $fromDate, string $toDate): array;
}

<?php

declare(strict_types=1);

namespace BookingSlots\Core\Contracts;

use BookingSlots\Core\Data\ScheduleRule;

/** Fuente de horarios semanales (tabla propia de cada sistema). */
interface ScheduleProvider
{
    /** @return list<ScheduleRule> */
    public function rulesFor(int|string $resourceId, int|string|null $scopeId): array;
}

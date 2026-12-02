<?php

declare(strict_types=1);

namespace BookingSlots\Core\Contracts;

use BookingSlots\Core\ValueObjects\TimeRange;

/**
 * Turnos ya tomados que ocupan capacidad del recurso en la ventana.
 * Cada sistema decide qué estados ocupan (sigcm: pending, confirmed, checked_in, igual que su EXCLUDE gist).
 * Un intervalo repetido cuenta dos veces (capacidad > 1).
 */
interface OccupancyProvider
{
    /** @return list<TimeRange> */
    public function occupied(int|string $resourceId, int|string|null $scopeId, TimeRange $window, int|string|null $ignoreBookingId = null): array;
}

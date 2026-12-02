<?php

declare(strict_types=1);

namespace BookingSlots\Core\Testing;

use BookingSlots\Core\Contracts\OccupancyProvider;
use BookingSlots\Core\ValueObjects\TimeRange;

final class InMemoryOccupancyProvider implements OccupancyProvider
{
    /** @param array<int|string, array<int|string, TimeRange>> $byResource  [resourceId => [bookingId => rango]] */
    public function __construct(private array $byResource = []) {}

    public function occupied(int|string $resourceId, int|string|null $scopeId, TimeRange $window, int|string|null $ignoreBookingId = null): array
    {
        $result = [];

        foreach ($this->byResource[$resourceId] ?? [] as $bookingId => $range) {
            if ($bookingId !== $ignoreBookingId && $range->overlaps($window)) {
                $result[] = $range;
            }
        }

        return $result;
    }
}

<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Tests\Fixtures;

use BookingSlots\Core\Contracts\OccupancyProvider;
use BookingSlots\Core\ValueObjects\TimeRange;

/**
 * Ocupación en memoria: la app real la resuelve sobre sus citas.
 */
final class ArrayOccupancyProvider implements OccupancyProvider
{
    /** @var list<TimeRange> */
    private array $ranges = [];

    public function occupy(TimeRange $range): self
    {
        $this->ranges[] = $range;

        return $this;
    }

    /** @return list<TimeRange> */
    public function occupied(int|string $resourceId, int|string|null $scopeId, TimeRange $window, int|string|null $ignoreBookingId = null): array
    {
        return array_values(array_filter(
            $this->ranges,
            static fn (TimeRange $range): bool => $range->overlaps($window),
        ));
    }
}

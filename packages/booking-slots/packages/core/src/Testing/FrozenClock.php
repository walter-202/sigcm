<?php

declare(strict_types=1);

namespace BookingSlots\Core\Testing;

use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

final class FrozenClock implements ClockInterface
{
    public function __construct(private CarbonImmutable $now) {}

    public function now(): CarbonImmutable
    {
        return $this->now;
    }
}

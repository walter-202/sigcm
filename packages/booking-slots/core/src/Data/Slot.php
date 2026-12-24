<?php

declare(strict_types=1);

namespace BookingSlots\Core\Data;

use BookingSlots\Core\Enums\SlotStatus;
use BookingSlots\Core\ValueObjects\TimeRange;

final readonly class Slot
{
    public function __construct(
        public TimeRange $range,
        public SlotStatus $status,
        public int $capacity = 1,
        public int $taken = 0,
    ) {}

    public function isBookable(): bool
    {
        return $this->status->isBookable();
    }

    public function remaining(): int
    {
        return max(0, $this->capacity - $this->taken);
    }

    /** Clave estable para formularios: inicio en UTC, ISO 8601. */
    public function key(): string
    {
        return $this->range->start->toIso8601ZuluString();
    }

    public function localLabel(string $timezone): string
    {
        return $this->range->start->setTimezone($timezone)->format('H:i')
            .' – '.$this->range->end->setTimezone($timezone)->format('H:i');
    }
}

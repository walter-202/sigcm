<?php

declare(strict_types=1);

namespace BookingSlots\Core\Data;

use InvalidArgumentException;

final readonly class AvailabilityQuery
{
    public function __construct(
        public int|string $resourceId,
        public int|string|null $scopeId,
        /** Fecha local del ámbito, 'Y-m-d'. */
        public string $date,
        public int $durationMinutes,
        public string $timezone = 'UTC',
        public int $minLeadMinutes = 0,
    ) {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new InvalidArgumentException('La fecha debe tener formato Y-m-d.');
        }

        if ($durationMinutes < 5) {
            throw new InvalidArgumentException('La duración del slot debe ser de al menos 5 minutos.');
        }
    }

    public function forDate(string $date): self
    {
        return new self($this->resourceId, $this->scopeId, $date, $this->durationMinutes, $this->timezone, $this->minLeadMinutes);
    }
}

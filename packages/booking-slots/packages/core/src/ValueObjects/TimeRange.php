<?php

declare(strict_types=1);

namespace BookingSlots\Core\ValueObjects;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Intervalo semiabierto [start, end) en UTC. Misma semántica que tstzrange(..., '[)') de PostgreSQL:
 * dos turnos contiguos (10:00-10:30 y 10:30-11:00) no se solapan.
 */
final readonly class TimeRange
{
    public CarbonImmutable $start;

    public CarbonImmutable $end;

    public function __construct(CarbonImmutable $start, CarbonImmutable $end)
    {
        if ($end->lessThanOrEqualTo($start)) {
            throw new InvalidArgumentException('El fin del intervalo debe ser posterior al inicio.');
        }

        $this->start = $start->utc();
        $this->end = $end->utc();
    }

    public static function fromLocal(string $date, string $startTime, string $endTime, string $timezone): self
    {
        return new self(self::localDateTime($date, $startTime, $timezone), self::localDateTime($date, $endTime, $timezone));
    }

    /** Fecha y hora de pared en una zona ('Y-m-d', 'H:i'). */
    public static function localDateTime(string $date, string $time, string $timezone): CarbonImmutable
    {
        $value = CarbonImmutable::createFromFormat('Y-m-d H:i', "{$date} {$time}", $timezone);

        if (! $value instanceof CarbonImmutable) {
            throw new InvalidArgumentException("Fecha u hora inválida: {$date} {$time}.");
        }

        return $value;
    }

    public function overlaps(self $other): bool
    {
        return $this->start->lessThan($other->end) && $other->start->lessThan($this->end);
    }

    public function minutes(): int
    {
        return (int) $this->start->diffInMinutes($this->end);
    }

    public function equals(self $other): bool
    {
        return $this->start->equalTo($other->start) && $this->end->equalTo($other->end);
    }
}

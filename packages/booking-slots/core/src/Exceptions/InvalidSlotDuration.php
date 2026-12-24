<?php

declare(strict_types=1);

namespace BookingSlots\Core\Exceptions;

use DomainException;

final class InvalidSlotDuration extends DomainException
{
    /** @param list<int> $allowed */
    public static function notAllowed(int $minutes, array $allowed): self
    {
        return new self("La duración de {$minutes} min no está permitida. Permitidas: ".implode(', ', $allowed).' min.');
    }
}

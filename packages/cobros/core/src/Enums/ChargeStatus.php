<?php

declare(strict_types=1);

namespace Walter\Cobros\Enums;

/**
 * Estado normalizado de un cobro, independiente del código del banco.
 */
enum ChargeStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case Expired = 'expired';
    case Cancelled = 'cancelled';
    case Unknown = 'unknown';

    public function isFinal(): bool
    {
        return in_array($this, [self::Paid, self::Expired, self::Cancelled], true);
    }
}

<?php

declare(strict_types=1);

namespace Walter\Cobros\Enums;

/**
 * Estado del cobro (documento que agrupa uno o más pagos).
 */
enum ChargeState: string
{
    case Open = 'open';
    case Paid = 'paid';
    case Voided = 'voided';
    case RequiresReview = 'requires_review';
}

<?php

declare(strict_types=1);

namespace Walter\Cobros\Enums;

/**
 * Estado de un pago local.
 *
 * `Processing` es el estado en que nace un pago QR mientras se habla con el
 * banco; `RequiresReview` es la salida para pagos tardíos, montos distintos o
 * resultados ambiguos, que nunca se rechazan por el reloj local.
 */
enum PaymentStatus: string
{
    case Processing = 'processing';
    case Completed = 'completed';
    case Rejected = 'rejected';
    case RequiresReview = 'requires_review';
    case Cancelled = 'cancelled';
}

<?php

declare(strict_types=1);

namespace Walter\Cobros\Enums;

/**
 * Estado de un pago local.
 *
 * `Processing` es el estado en que nace un pago QR mientras se habla con el
 * banco; `PendingVerification` es el de un pago manual informado (transferencia,
 * tarjeta, voucher) que espera que alguien autorizado lo verifique.
 * `RequiresReview` es la salida para pagos tardíos, montos distintos o
 * resultados ambiguos, que nunca se rechazan por el reloj local.
 */
enum PaymentStatus: string
{
    case Processing = 'processing';
    case PendingVerification = 'pending_verification';
    case Completed = 'completed';
    case Rejected = 'rejected';
    case RequiresReview = 'requires_review';
    case Cancelled = 'cancelled';

    /**
     * Estados que cuentan como dinero recibido.
     */
    public function isSettled(): bool
    {
        return $this === self::Completed;
    }

    /**
     * Estados que todavía pueden cambiar por una verificación o consulta.
     */
    public function isOpen(): bool
    {
        return in_array($this, [self::Processing, self::PendingVerification, self::RequiresReview], true);
    }

    public function label(): string
    {
        return __('cobros::messages.payment_status.'.$this->value);
    }
}

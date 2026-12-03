<?php

declare(strict_types=1);

namespace Walter\Cobros\Exceptions;

/**
 * Tras confirmar la anulación, la reconsulta no permite decidir.
 *
 * El banco devolvió un estado desconocido o un monto distinto, así que el pago
 * queda en revisión y **no** se crea un QR nuevo: generar otro mientras el
 * resultado no está claro podría duplicar el cobro.
 */
final class ReconsultNeedsReview extends CobrosException
{
    public static function forPayment(string $externalId, ?string $reason = null): self
    {
        return new self(
            "La reconsulta del QR [{$externalId}] quedó en revisión"
            .($reason !== null ? ": {$reason}" : '. Revisa el pago antes de generar otro QR.'),
        );
    }
}

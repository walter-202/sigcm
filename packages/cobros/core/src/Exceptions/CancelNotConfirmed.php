<?php

declare(strict_types=1);

namespace Walter\Cobros\Exceptions;

/**
 * El banco no confirmó la anulación de un QR.
 *
 * Bloquea la regeneración: crear un QR nuevo mientras el viejo sigue vivo en el
 * banco abre la puerta a un doble cobro. La UI debe ofrecer reintentar la
 * anulación o revisar el cobro a mano.
 */
final class CancelNotConfirmed extends CobrosException
{
    public static function forPayment(string $externalId, ?string $reason = null): self
    {
        return new self(
            "El banco no confirmó la anulación del QR [{$externalId}]"
            .($reason !== null ? ": {$reason}" : '. Reintenta o revisa el cobro antes de generar otro QR.'),
        );
    }
}

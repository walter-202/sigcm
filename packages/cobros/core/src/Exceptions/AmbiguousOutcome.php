<?php

declare(strict_types=1);

namespace Walter\Cobros\Exceptions;

/**
 * No se sabe si la operación se aplicó (timeout, respuesta ilegible).
 *
 * El núcleo deja el pago en `unknown` y lo resuelve consultando; jamás genera
 * un segundo QR por esta excepción.
 */
final class AmbiguousOutcome extends CobrosException
{
    public static function forDriver(string $driver, ?string $reason = null): self
    {
        return new self("Resultado ambiguo del gateway [{$driver}]".($reason !== null ? ": {$reason}" : '.'), previous: null);
    }
}

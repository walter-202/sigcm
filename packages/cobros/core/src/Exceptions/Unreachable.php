<?php

declare(strict_types=1);

namespace Walter\Cobros\Exceptions;

/**
 * El banco no responde o la red falló antes de saber el resultado.
 */
final class Unreachable extends CobrosException
{
    public static function forDriver(string $driver, ?string $reason = null): self
    {
        return new self("El gateway [{$driver}] no está disponible".($reason !== null ? ": {$reason}" : '.'), previous: null);
    }
}

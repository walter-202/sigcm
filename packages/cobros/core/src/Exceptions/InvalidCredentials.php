<?php

declare(strict_types=1);

namespace Walter\Cobros\Exceptions;

/**
 * Faltan credenciales o el esquema del driver no se cumple.
 */
final class InvalidCredentials extends CobrosException
{
    /**
     * @param  list<string>  $missing
     */
    public static function missing(string $driver, array $missing): self
    {
        return new self("Faltan credenciales de [{$driver}]: ".implode(', ', $missing).'.');
    }
}

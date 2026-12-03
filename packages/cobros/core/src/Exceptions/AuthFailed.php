<?php

declare(strict_types=1);

namespace Walter\Cobros\Exceptions;

/**
 * Las credenciales del driver no son válidas o expiraron.
 */
final class AuthFailed extends CobrosException
{
    public static function forDriver(string $driver): self
    {
        return new self("El gateway [{$driver}] rechazó las credenciales.");
    }
}

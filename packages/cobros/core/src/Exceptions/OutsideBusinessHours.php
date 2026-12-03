<?php

declare(strict_types=1);

namespace Walter\Cobros\Exceptions;

/**
 * El banco solo opera en horario de oficina y la llamada cae fuera.
 */
final class OutsideBusinessHours extends CobrosException
{
    public static function forDriver(string $driver): self
    {
        return new self("El gateway [{$driver}] está fuera de su horario de operación.");
    }
}

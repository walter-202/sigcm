<?php

declare(strict_types=1);

namespace Walter\Cobros\Exceptions;

/**
 * El banco rechazó la operación con un motivo conocido.
 */
final class Rejected extends CobrosException
{
    public static function withReason(string $reason, ?string $code = null): self
    {
        return new self(trim("Operación rechazada: {$reason}".($code !== null ? " ({$code})" : '')));
    }
}

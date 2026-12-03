<?php

declare(strict_types=1);

namespace Walter\Cobros\Exceptions;

/**
 * El cobro no admite la operación (ya está pagado, anulado o en revisión).
 */
final class ChargeNotPayable extends CobrosException
{
    public static function because(string $reason): self
    {
        return new self($reason);
    }
}

<?php

declare(strict_types=1);

namespace App\Exceptions\Domain;

use Throwable;

/**
 * La cita no admite la transición de estado solicitada.
 */
final class TransicionNoPermitida extends DomainException
{
    public function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 'transicion_no_permitida', $previous);
    }
}

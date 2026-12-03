<?php

declare(strict_types=1);

namespace App\Exceptions\Domain;

use Throwable;

/**
 * Violación genérica de integridad detectada por PostgreSQL que no tiene una
 * excepción de dominio específica (por ejemplo, un CHECK o una clave foránea).
 */
final class IntegridadDeDatos extends DomainException
{
    public function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 'integridad_de_datos', $previous);
    }
}

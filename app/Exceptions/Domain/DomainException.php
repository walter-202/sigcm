<?php

declare(strict_types=1);

namespace App\Exceptions\Domain;

use InvalidArgumentException;
use Throwable;

/**
 * Error de integridad de datos de dominio.
 *
 * Hereda de `InvalidArgumentException` por compatibilidad: las Actions de citas
 * antes lanzaban esa excepción y las pantallas la capturaban. Lleva un mensaje en
 * español listo para mostrar y conserva la excepción original para depurar.
 */
class DomainException extends InvalidArgumentException
{
    public function __construct(
        string $message,
        private readonly ?string $reason = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * Clave estable para pruebas y para la UI (p. ej. `cita_solapada`).
     */
    public function reason(): ?string
    {
        return $this->reason;
    }
}

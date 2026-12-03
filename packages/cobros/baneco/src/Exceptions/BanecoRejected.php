<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco\Exceptions;

use Walter\Cobros\Exceptions\CobrosException;

/**
 * El banco respondió con un error de negocio propio de QR Simple.
 *
 * Conserva el código del banco para el log. El mensaje crudo del banco no se
 * propaga al usuario: `BanecoMessages` lo traduce a un texto propio.
 */
final class BanecoRejected extends CobrosException
{
    public function __construct(
        public readonly string $bankCode,
        private readonly string $bankMessage = '',
    ) {
        parent::__construct("Baneco rechazó la operación ({$bankCode}).");
    }

    /**
     * Datos no secretos para el log.
     *
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return ['bank_code' => $this->bankCode];
    }

    /**
     * Mensaje del banco, solo para diagnóstico interno.
     */
    public function bankMessage(): string
    {
        return $this->bankMessage;
    }
}

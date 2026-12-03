<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco\Exceptions;

use Walter\Cobros\Exceptions\CobrosException;

/**
 * El banco respondió con un error de negocio.
 *
 * Solo conserva el código: el mensaje del banco no se guarda ni se propaga,
 * porque acababa en `review_reason` y en eventos visibles al usuario (B8). El
 * diagnóstico vive en el log del cliente, con el código y un hash del mensaje.
 */
final class BanecoRejected extends CobrosException
{
    public function __construct(public readonly string $bankCode)
    {
        parent::__construct('Baneco rechazó la operación ('.$bankCode.').');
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
}

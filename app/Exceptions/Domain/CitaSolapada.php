<?php

declare(strict_types=1);

namespace App\Exceptions\Domain;

use Throwable;

/**
 * El médico ya tiene una cita activa en ese bloque horario.
 *
 * Proviene de la restricción de exclusión `ex_doctor_active_appointment_overlap`
 * (SQLSTATE 23P01) o del trigger `fn_validar_solapamiento_cita` (P0001).
 */
final class CitaSolapada extends DomainException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(
            __('dominio.cita_solapada'),
            'cita_solapada',
            $previous,
        );
    }
}

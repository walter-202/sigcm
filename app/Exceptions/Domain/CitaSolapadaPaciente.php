<?php

declare(strict_types=1);

namespace App\Exceptions\Domain;

use Throwable;

/**
 * El paciente ya tiene otra cita activa en ese bloque horario.
 *
 * Proviene del trigger `fn_validar_solapamiento_paciente` (P0001) o de la
 * restricción `ex_patient_active_appointment_overlap` (23P01). Se distingue del
 * solape de médico para que el mensaje diga qué recurso está ocupado.
 */
final class CitaSolapadaPaciente extends DomainException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(
            __('dominio.cita_solapada_paciente'),
            'cita_solapada_paciente',
            $previous,
        );
    }
}

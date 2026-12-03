<?php

declare(strict_types=1);

namespace App\Exceptions\Domain;

use App\Enums\AppointmentStatus;
use Throwable;

/**
 * Una cita nueva se intentó crear en un estado que no es agendable.
 *
 * Solo `pending` y `confirmed` son válidos al reservar: una cita no nace
 * atendida, cerrada ni vencida.
 */
final class EstadoNoAgendable extends DomainException
{
    public function __construct(AppointmentStatus $status, ?Throwable $previous = null)
    {
        parent::__construct(
            __('dominio.estado_no_agendable', ['status' => $status->getLabel()]),
            'estado_no_agendable',
            $previous,
        );
    }
}

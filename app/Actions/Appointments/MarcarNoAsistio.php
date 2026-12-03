<?php

declare(strict_types=1);

namespace App\Actions\Appointments;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Support\Appointments\TransitionsAppointmentStatus;

/**
 * Marca la cita como inasistencia cuando el paciente no acude.
 */
final class MarcarNoAsistio
{
    use TransitionsAppointmentStatus;

    public function handle(Appointment $appointment, ?int $actorUserId = null): Appointment
    {
        return $this->transitionTo(
            appointment: $appointment,
            target: AppointmentStatus::NoShow,
            allowedFrom: [AppointmentStatus::Pending, AppointmentStatus::Confirmed],
            actorUserId: $actorUserId,
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Actions\Appointments;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Support\Appointments\TransitionsAppointmentStatus;

/**
 * Confirma una cita pendiente.
 */
final class ConfirmarCita
{
    use TransitionsAppointmentStatus;

    public function handle(Appointment $appointment, ?int $actorUserId = null): Appointment
    {
        return $this->transitionTo(
            appointment: $appointment,
            target: AppointmentStatus::Confirmed,
            allowedFrom: [AppointmentStatus::Pending],
            actorUserId: $actorUserId,
        );
    }
}

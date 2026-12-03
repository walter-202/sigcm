<?php

declare(strict_types=1);

namespace App\Actions\Appointments;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Support\Appointments\TransitionsAppointmentStatus;

/**
 * Registra la llegada del paciente a sala de espera.
 */
final class RegistrarLlegada
{
    use TransitionsAppointmentStatus;

    public function handle(Appointment $appointment, ?int $actorUserId = null): Appointment
    {
        return $this->transitionTo(
            appointment: $appointment,
            target: AppointmentStatus::CheckedIn,
            allowedFrom: [AppointmentStatus::Pending, AppointmentStatus::Confirmed],
            actorUserId: $actorUserId,
        );
    }
}

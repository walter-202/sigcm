<?php

declare(strict_types=1);

namespace App\Actions\Appointments;

use App\Contracts\ClinicalNotifier;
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
        $checkedIn = $this->transitionTo(
            appointment: $appointment,
            target: AppointmentStatus::CheckedIn,
            allowedFrom: [AppointmentStatus::Pending, AppointmentStatus::Confirmed],
            actorUserId: $actorUserId,
        );

        rescue(fn () => app(ClinicalNotifier::class)->patientCheckedIn($checkedIn, $actorUserId));

        return $checkedIn;
    }
}

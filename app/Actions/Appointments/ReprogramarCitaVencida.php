<?php

declare(strict_types=1);

namespace App\Actions\Appointments;

use App\Data\Appointments\ReprogramarCitaData;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use Illuminate\Support\Facades\DB;

/**
 * Regulariza una cita vencida pasándola a confirmada con motivo auditado y
 * reprogramándola dentro de una sola transacción (#22).
 */
final class ReprogramarCitaVencida
{
    public function __construct(
        private readonly CorregirEstadoCita $corregirEstado,
        private readonly ReprogramarCita $reprogramar,
    ) {}

    public function handle(Appointment $appointment, ?int $actorUserId, ReprogramarCitaData $data): Appointment
    {
        return DB::transaction(function () use ($appointment, $actorUserId, $data): Appointment {
            $corrected = $this->corregirEstado->handle(
                appointment: $appointment,
                actorUserId: $actorUserId,
                targetStatus: AppointmentStatus::Confirmed,
                reason: $data->reason,
            );

            return $this->reprogramar->handle($corrected, $actorUserId, $data);
        });
    }
}

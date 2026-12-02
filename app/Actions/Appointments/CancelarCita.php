<?php

declare(strict_types=1);

namespace App\Actions\Appointments;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Services\SigcmDatabaseService;
use App\Support\Appointments\AppointmentAuditTrail;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Cancela una cita activa exigiendo y guardando el motivo, dentro de una
 * transacción propia para que un rechazo del trigger no aborte la conexión.
 * El motivo queda en `cancellation_reason` y en la bitácora de auditoría.
 */
final class CancelarCita
{
    public function __construct(private readonly SigcmDatabaseService $service) {}

    public function handle(Appointment $appointment, ?int $actorUserId, string $reason): Appointment
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException(__('sigcm.schedule.errors.cancellation_reason_required'));
        }

        return DB::transaction(function () use ($appointment, $actorUserId, $reason): Appointment {
            $previousStatus = $appointment->currentStatus();

            $cancelled = $this->service->cancelarCita($appointment, $actorUserId);

            $cancelled->forceFill(['cancellation_reason' => $reason])->save();

            AppointmentAuditTrail::recordReason(
                $cancelled,
                $actorUserId,
                $previousStatus,
                AppointmentStatus::Cancelled,
                $reason,
            );

            return $cancelled->refresh();
        });
    }
}

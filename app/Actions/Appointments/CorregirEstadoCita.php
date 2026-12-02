<?php

declare(strict_types=1);

namespace App\Actions\Appointments;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Services\SigcmDatabaseService;
use App\Support\Appointments\AppointmentAuditTrail;
use App\Support\Appointments\AppointmentStatusPolicy;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Corrige el estado de una cita ya cerrada (por ejemplo, una cita marcada como
 * vencida que sí se atendió). La transición queda registrada en audit_events por
 * el trigger de la tabla, que además guarda el estado anterior y el nuevo.
 */
final class CorregirEstadoCita
{
    public function __construct(
        private readonly SigcmDatabaseService $service,
        private readonly AppointmentStatusPolicy $policy,
    ) {}

    public function handle(
        Appointment $appointment,
        ?int $actorUserId,
        AppointmentStatus $targetStatus,
        string $reason,
    ): Appointment {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException(__('sigcm.schedule.errors.correction_reason_required'));
        }

        return DB::transaction(function () use ($appointment, $actorUserId, $targetStatus, $reason): Appointment {
            $this->service->bindActor($actorUserId);

            $locked = Appointment::query()->whereKey($appointment->id)->lockForUpdate()->firstOrFail();
            $current = $locked->currentStatus();

            if (! $current->isTerminal()) {
                throw new InvalidArgumentException(__('sigcm.schedule.errors.invalid_transition', [
                    'from' => $current->getLabel(),
                    'to' => $targetStatus->getLabel(),
                ]));
            }

            if (! in_array($targetStatus, $this->policy->correctionsFrom($current), true)) {
                throw new InvalidArgumentException(__('sigcm.schedule.form.correctable_terminal', [
                    'status' => $current->getLabel(),
                ]));
            }

            $locked->forceFill([
                'status' => $targetStatus,
                'cancellation_reason' => $targetStatus === AppointmentStatus::Cancelled
                    ? $reason
                    : $locked->cancellationReason(),
            ])->save();

            AppointmentAuditTrail::recordReason($locked, $actorUserId, $current, $targetStatus, $reason);

            return $locked->refresh();
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Actions\Appointments;

use App\Enums\AppointmentStatus;
use App\Exceptions\Domain\TransicionNoPermitida;
use App\Models\Appointment;
use App\Support\Appointments\AppointmentAuditTrail;
use App\Support\Appointments\AppointmentStatusPolicy;
use App\Support\Appointments\TransitionsAppointmentStatus;
use App\Support\Database\PostgresErrorTranslator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Corrige el estado de una cita ya cerrada (por ejemplo, una vencida que sí se
 * atendió). La corrección queda en `audit_events` con su motivo, dentro de la
 * misma transacción que el cambio.
 */
final class CorregirEstadoCita
{
    use TransitionsAppointmentStatus;

    public function __construct(
        private readonly AppointmentStatusPolicy $policy,
        private readonly PostgresErrorTranslator $translator,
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

        try {
            return DB::transaction(function () use ($appointment, $actorUserId, $targetStatus, $reason): Appointment {
                $this->bindActor($actorUserId);

                $locked = Appointment::query()->whereKey($appointment->getKey())->lockForUpdate()->firstOrFail();
                $current = $locked->currentStatus();

                if (! $current->isTerminal()) {
                    throw new TransicionNoPermitida(__('dominio.transicion_no_permitida', [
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
        } catch (TransicionNoPermitida|InvalidArgumentException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw $this->translator->translate($exception);
        }
    }
}

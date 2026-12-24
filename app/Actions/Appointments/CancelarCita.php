<?php

declare(strict_types=1);

namespace App\Actions\Appointments;

use App\Actions\Cobros\AnularCobroDeCita;
use App\Contracts\ClinicalNotifier;
use App\Enums\AppointmentStatus;
use App\Exceptions\Domain\DomainException;
use App\Models\Appointment;
use App\Support\Appointments\AppointmentAuditTrail;
use App\Support\Appointments\TransitionsAppointmentStatus;
use App\Support\Database\PostgresErrorTranslator;
use InvalidArgumentException;
use Throwable;

/**
 * Cancela una cita activa exigiendo y guardando el motivo.
 *
 * El motivo queda en `cancellation_reason` y en la bitácora de auditoría. Todo
 * ocurre dentro de una transacción propia, así que un rechazo del trigger no
 * deja la conexión abortada.
 */
final class CancelarCita
{
    use TransitionsAppointmentStatus;

    public function __construct(private readonly PostgresErrorTranslator $translator) {}

    public function handle(Appointment $appointment, ?int $actorUserId, string $reason): Appointment
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException(__('sigcm.schedule.errors.cancellation_reason_required'));
        }

        $previousStatus = $appointment->currentStatus();

        try {
            $cancelled = $this->transitionWith(
                appointment: $appointment,
                target: AppointmentStatus::Cancelled,
                allowedFrom: [
                    AppointmentStatus::Pending,
                    AppointmentStatus::Confirmed,
                    AppointmentStatus::CheckedIn,
                    AppointmentStatus::Expired,
                ],
                actorUserId: $actorUserId,
                callback: function (Appointment $cancelled) use ($actorUserId, $previousStatus, $reason): Appointment {
                    $cancelled->forceFill(['cancellation_reason' => $reason])->save();

                    // #38: cancelar una cita con pagos no borra nada financiero;
                    // el cobro queda anulado con saldo pendiente de devolución.
                    app(AnularCobroDeCita::class)->execute($cancelled, $reason);

                    AppointmentAuditTrail::recordReason(
                        $cancelled,
                        $actorUserId,
                        $previousStatus,
                        AppointmentStatus::Cancelled,
                        $reason,
                    );

                    return $cancelled->refresh();
                },
            );
        } catch (DomainException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw $this->translator->translate($exception);
        }

        rescue(fn () => app(ListaDeEspera::class)->liberar($cancelled, $cancelled->starts_at, $cancelled->ends_at));
        rescue(fn () => app(ClinicalNotifier::class)->appointmentCancelled($cancelled, $actorUserId));

        return $cancelled;
    }
}

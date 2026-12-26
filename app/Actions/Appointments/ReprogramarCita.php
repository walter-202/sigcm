<?php

declare(strict_types=1);

namespace App\Actions\Appointments;

use App\Contracts\ClinicalNotifier;
use App\Data\Appointments\ReprogramarCitaData;
use App\Exceptions\Domain\DomainException;
use App\Models\Appointment;
use App\Support\Appointments\AppointmentSchedulePolicy;
use App\Support\Appointments\DisponibilidadAgenda;
use App\Support\Database\PostgresErrorTranslator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Reprograma una cita existente.
 *
 * Valida zona horaria, pasado, horario de atención y solape del paciente, y
 * delega el historial y el bloqueo en `sp_reprogramar_cita_segura` (que guarda
 * la fila en `appointment_reschedules`). Todo dentro de una transacción propia.
 */
final class ReprogramarCita
{
    public function __construct(private readonly PostgresErrorTranslator $translator) {}

    public function handle(Appointment $appointment, ?int $actorUserId, ReprogramarCitaData $data): Appointment
    {
        $reason = trim($data->reason);

        if ($reason === '') {
            throw new InvalidArgumentException(__('sigcm.schedule.errors.reschedule_reason_required'));
        }

        $policy = AppointmentSchedulePolicy::for($appointment);
        $start = $policy->toLocal($data->newStart);
        $end = $policy->toLocal($data->newEnd);

        $policy->assertStartIsSchedulable($start);
        $policy->assertEndsAfterStart($start, $end);
        $policy->assertEndIsSchedulable($end);
        $policy->assertPatientHasNoOverlap($appointment->patientIdentifier(), $start, $end);

        $previousStart = $appointment->starts_at->copy();
        $previousEnd = $appointment->ends_at->copy();

        try {
            DB::transaction(function () use ($appointment, $actorUserId, $start, $end, $reason): void {
                // Una reasignación o un movimiento simultáneo invalidan el horario visto por recepción.
                $current = Appointment::query()->lockForUpdate()->find($appointment->getKey());
                if ($current === null || $current->doctor_id !== $appointment->doctor_id
                    || $current->site_id !== $appointment->site_id || $current->patient_id !== $appointment->patient_id
                    || $current->starts_at->ne($appointment->starts_at) || $current->ends_at->ne($appointment->ends_at)) {
                    throw new InvalidArgumentException(__('ajustes.agenda.appointment_changed'));
                }

                app(DisponibilidadAgenda::class)->ensureBookable($current->doctor_id, $current->site_id, $start, $end);
                DB::statement(
                    "SELECT set_config('app.current_user_id', ?, true)",
                    [$actorUserId === null ? '' : (string) $actorUserId],
                );

                DB::statement(
                    'CALL sp_reprogramar_cita_segura(
                        CAST(? AS BIGINT),
                        CAST(? AS BIGINT),
                        CAST(? AS TIMESTAMPTZ),
                        CAST(? AS TIMESTAMPTZ),
                        CAST(? AS TEXT)
                    )',
                    [
                        (int) $appointment->getKey(),
                        $actorUserId,
                        $start->format('Y-m-d H:i:sP'),
                        $end->format('Y-m-d H:i:sP'),
                        $reason,
                    ],
                );
            });
        } catch (DomainException|InvalidArgumentException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw $this->translator->translate($exception);
        }

        $refreshed = $appointment->refresh();
        rescue(fn () => app(ListaDeEspera::class)->reservar($refreshed));
        rescue(fn () => app(ListaDeEspera::class)->liberar($refreshed, $previousStart, $previousEnd));
        rescue(fn () => app(ClinicalNotifier::class)->appointmentRescheduled($refreshed, $previousStart, $actorUserId));

        return $refreshed;
    }
}

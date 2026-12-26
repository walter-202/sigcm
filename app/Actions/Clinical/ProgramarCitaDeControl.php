<?php

declare(strict_types=1);

namespace App\Actions\Clinical;

use App\Actions\Appointments\ReservarCita;
use App\Data\Appointments\ReservarCitaData;
use App\Enums\AppointmentStatus;
use App\Enums\FollowUpStatus;
use App\Exceptions\Domain\TransicionNoPermitida;
use App\Models\Appointment;
use App\Models\FollowUpPlan;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Crea la cita confirmada de control delegando en `ReservarCita` y enlaza el plan clínico.
 */
final class ProgramarCitaDeControl
{
    public function __construct(private readonly ReservarCita $reservarCita) {}

    public function handle(
        FollowUpPlan $plan,
        int $patientId,
        int $doctorId,
        ?int $actorUserId,
        CarbonInterface|string $startsAt,
        CarbonInterface|string $endsAt,
    ): Appointment {
        return DB::transaction(function () use ($plan, $patientId, $doctorId, $actorUserId, $startsAt, $endsAt): Appointment {
            // Mismo orden que las correcciones de estado y la firma: cita antes del plan.
            $previous = $plan->appointment_id === null ? null
                : Appointment::query()->lockForUpdate()->find($plan->appointment_id);
            $current = FollowUpPlan::query()->lockForUpdate()->findOrFail($plan->id);
            $current->setRelation('appointment', $previous);
            $origin = $current->originatingConsultation;

            if ($current->appointment_id !== $plan->appointment_id || ! $current->canScheduleControl()
                || $origin === null || $origin->patient_id !== $patientId
                || ($origin->appointment_id !== null && $origin->appointment === null)) {
                throw new TransicionNoPermitida(__('dominio.follow_up_changed'));
            }

            DB::statement("SELECT set_config('app.current_user_id', ?, true)", [(string) $actorUserId]);
            $siteId = $origin->appointment->site_id ?? $previous?->site_id;
            $goal = (string) $current->goal;

            $appointment = $this->reservarCita->handle(new ReservarCitaData(
                patientId: $patientId,
                doctorId: $doctorId,
                startsAt: $startsAt,
                endsAt: $endsAt,
                createdByUserId: $actorUserId,
                reason: "Control: {$goal}",
                status: AppointmentStatus::Confirmed,
                siteId: $siteId,
            ));

            $current->update([
                'appointment_id' => $appointment->id,
                'status' => FollowUpStatus::Scheduled,
            ]);

            return $appointment;
        });
    }
}

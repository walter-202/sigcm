<?php

declare(strict_types=1);

namespace App\Actions\Clinical;

use App\Enums\AppointmentStatus;
use App\Enums\FollowUpStatus;
use App\Models\Appointment;
use App\Models\FollowUpPlan;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Crea la cita confirmada de control y enlaza el plan de seguimiento clínico.
 */
final class ProgramarCitaDeControl
{
    public function handle(
        FollowUpPlan $plan,
        int $patientId,
        int $doctorId,
        ?int $actorUserId,
        CarbonInterface|string $startsAt,
        CarbonInterface|string $endsAt,
    ): Appointment {
        return DB::transaction(static function () use ($plan, $patientId, $doctorId, $actorUserId, $startsAt, $endsAt): Appointment {
            $goal = (string) $plan->getAttribute('goal');

            $appointment = Appointment::query()->create([
                'patient_id' => $patientId,
                'doctor_id' => $doctorId,
                'created_by_user_id' => $actorUserId,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'status' => AppointmentStatus::Confirmed,
                'reason' => "Control: {$goal}",
            ]);

            $plan->update([
                'appointment_id' => $appointment->id,
                'status' => FollowUpStatus::Scheduled,
            ]);

            return $appointment;
        });
    }
}

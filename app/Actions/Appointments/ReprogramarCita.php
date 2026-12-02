<?php

declare(strict_types=1);

namespace App\Actions\Appointments;

use App\Models\Appointment;
use App\Services\SigcmDatabaseService;
use App\Support\Appointments\AppointmentSchedulePolicy;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Reprograma una cita validando zona horaria, pasado, horario de atención y
 * solape del paciente, y delega el historial a sp_reprogramar_cita_segura.
 */
final class ReprogramarCita
{
    public function __construct(private readonly SigcmDatabaseService $service) {}

    public function handle(
        Appointment $appointment,
        ?int $actorUserId,
        CarbonInterface|string $newStart,
        CarbonInterface|string $newEnd,
        string $reason,
    ): void {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException(__('sigcm.schedule.errors.reschedule_reason_required'));
        }

        $policy = AppointmentSchedulePolicy::for($appointment);
        $start = $policy->toLocal($newStart);
        $end = $policy->toLocal($newEnd);

        $policy->assertStartIsSchedulable($start);
        $policy->assertEndsAfterStart($start, $end);
        $policy->assertEndIsSchedulable($end);
        $policy->assertPatientHasNoOverlap($appointment->patientIdentifier(), $start, $end);

        DB::transaction(function () use ($appointment, $actorUserId, $start, $end, $reason): void {
            $this->service->reprogramarCitaSegura(
                appointmentId: (int) $appointment->id,
                changedByUserId: $actorUserId,
                newStart: $start->format('Y-m-d H:i:sP'),
                newEnd: $end->format('Y-m-d H:i:sP'),
                reason: $reason,
            );
        });
    }
}

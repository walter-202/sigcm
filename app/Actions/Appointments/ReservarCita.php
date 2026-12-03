<?php

declare(strict_types=1);

namespace App\Actions\Appointments;

use App\Data\Appointments\ReservarCitaData;
use App\Enums\AppointmentStatus;
use App\Exceptions\Domain\EstadoNoAgendable;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Support\Appointments\AppointmentSchedulePolicy;
use App\Support\Database\PostgresErrorTranslator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Reserva una cita nueva.
 *
 * Valida en servidor (pasado, horario de atención, solape del paciente y que el
 * médico y el paciente estén activos) y guarda dentro de su propia transacción.
 * Una cita nueva nace `pending` o `confirmed`, nunca en un estado atendido.
 */
final class ReservarCita
{
    public function __construct(private readonly PostgresErrorTranslator $translator) {}

    public function handle(ReservarCitaData $data): Appointment
    {
        $policy = AppointmentSchedulePolicy::for();
        $start = $policy->toLocal($data->startsAt);
        $end = $policy->toLocal($data->endsAt);

        $policy->assertStartIsSchedulable($start);
        $policy->assertEndsAfterStart($start, $end);
        $policy->assertEndIsSchedulable($end);

        $patient = Patient::query()->find($data->patientId);

        if (! $patient instanceof Patient || ! (bool) $patient->getAttribute('is_active')) {
            throw new InvalidArgumentException(__('sigcm.schedule.errors.patient_inactive'));
        }

        $doctor = Doctor::query()->find($data->doctorId);

        if (! $doctor instanceof Doctor || ! (bool) $doctor->getAttribute('is_active')) {
            throw new InvalidArgumentException(__('sigcm.schedule.errors.doctor_inactive'));
        }

        $policy->assertPatientHasNoOverlap($data->patientId, $start, $end);

        if (! in_array($data->status, AppointmentStatus::schedulableCases(), true)) {
            throw new EstadoNoAgendable($data->status);
        }

        try {
            return DB::transaction(fn (): Appointment => Appointment::query()->create([
                'patient_id' => $data->patientId,
                'doctor_id' => $data->doctorId,
                'created_by_user_id' => $data->createdByUserId,
                'starts_at' => $start,
                'ends_at' => $end,
                'status' => $data->status,
                'reason' => $data->reason,
            ]));
        } catch (\Throwable $exception) {
            throw $this->translator->translate($exception);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Queries;

use App\Enums\AppointmentStatus;
use App\Enums\ConsultationStatus;
use App\Models\Appointment;
use App\Models\MedicalConsultation;
use App\Models\User;
use App\Support\Sites\ClinicTimezone;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Lecturas operativas del escritorio diario del médico (#22).
 */
final class EscritorioMedicoQuery
{
    /**
     * Identificador del médico cuando la cuenta tiene permiso Shield para el
     * escritorio del médico y un perfil profesional vinculado.
     */
    public function doctorIdFor(?User $user): ?int
    {
        if (! $user instanceof User || ! $user->can('View:MedicoHoyWidget')) {
            return null;
        }

        $doctorId = $user->doctor?->getKey();

        return $doctorId !== null ? (int) $doctorId : null;
    }

    /**
     * Citas del día en curso para el médico conectado: en sala por llegada, confirmadas y pendientes.
     *
     * @return Builder<Appointment>
     */
    public function todayAppointments(int $doctorId): Builder
    {
        $localNow = app(ClinicTimezone::class)->now();
        $dayStart = $localNow->startOfDay()->setTimezone('UTC');
        $dayEnd = $localNow->endOfDay()->setTimezone('UTC');

        return Appointment::query()
            ->with(['patient', 'doctor', 'medicalConsultation'])
            ->where('doctor_id', $doctorId)
            ->whereBetween('starts_at', [$dayStart, $dayEnd])
            ->whereIn('status', AppointmentStatus::activeValues())
            ->orderByRaw("CASE status WHEN 'checked_in' THEN 1 WHEN 'confirmed' THEN 2 WHEN 'pending' THEN 3 ELSE 4 END ASC")
            ->orderByRaw("CASE WHEN status = 'checked_in' THEN updated_at ELSE starts_at END ASC");
    }

    /**
     * Minutos transcurridos desde que la cita ingresó a sala (`checked_in`).
     */
    public function waitMinutes(Appointment $appointment): ?int
    {
        if ($appointment->currentStatus() !== AppointmentStatus::CheckedIn) {
            return null;
        }

        $checkedInAt = $appointment->getAttribute('updated_at');

        if (! $checkedInAt instanceof CarbonInterface) {
            return null;
        }

        return (int) floor(max(0.0, (float) $checkedInAt->diffInMinutes(now())));
    }

    /**
     * Consultas clínicas en borrador pendientes de firma del médico.
     *
     * @return Builder<MedicalConsultation>
     */
    public function unsignedDrafts(int $doctorId): Builder
    {
        return MedicalConsultation::query()
            ->with(['patient', 'appointment', 'diagnoses'])
            ->where('doctor_id', $doctorId)
            ->where('status', ConsultationStatus::Draft->value)
            ->orderByDesc('occurred_at');
    }

    /**
     * Citas vencidas sin consulta asociada que requieren regularización por el médico.
     *
     * @return Builder<Appointment>
     */
    public function expiredAppointments(int $doctorId): Builder
    {
        return Appointment::query()
            ->with(['patient', 'doctor'])
            ->where('doctor_id', $doctorId)
            ->where('status', AppointmentStatus::Expired->value)
            ->whereDoesntHave('medicalConsultation')
            ->orderByDesc('starts_at');
    }
}

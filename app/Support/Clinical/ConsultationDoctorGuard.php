<?php

declare(strict_types=1);

namespace App\Support\Clinical;

use App\Filament\Resources\MedicalConsultations\Schemas\MedicalConsultationForm;
use App\Models\Appointment;
use App\Policies\MedicalConsultationPolicy;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Validación de propiedad de médico y cita al crear/editar consultas (#111).
 */
final class ConsultationDoctorGuard
{
    /**
     * @param  array<string, mixed>  $data
     */
    public static function resolveAttendingDoctorId(array $data): int
    {
        $currentDoctorId = MedicalConsultationForm::currentDoctorId();

        $appointmentId = filled($data['appointment_id'] ?? null) ? (int) $data['appointment_id'] : null;
        $appointment = $appointmentId !== null ? Appointment::query()->find($appointmentId) : null;

        if ($appointment instanceof Appointment) {
            self::assertAppointmentIsOwn($appointment, $currentDoctorId);
        }

        if ($currentDoctorId !== null) {
            return $currentDoctorId;
        }

        $requested = (int) ($data['doctor_id'] ?? 0);

        if ($requested > 0) {
            return $requested;
        }

        $appointmentDoctorId = $appointment?->getAttribute('doctor_id');

        if (filled($appointmentDoctorId)) {
            return (int) $appointmentDoctorId;
        }

        throw ValidationException::withMessages([
            'data.doctor_id' => __('sigcm.consultation.errors.doctor_required'),
        ]);
    }

    /**
     * @throws ValidationException
     */
    public static function assertAppointmentIsOwn(Appointment $appointment, ?int $currentDoctorId): void
    {
        if ($currentDoctorId === null) {
            return;
        }

        if (MedicalConsultationPolicy::hasSignOnBehalfPermission(Auth::user())) {
            return;
        }

        if ((int) $appointment->getAttribute('doctor_id') === $currentDoctorId) {
            return;
        }

        throw ValidationException::withMessages([
            'data.appointment_id' => __('sigcm.consultation.errors.appointment_not_own'),
        ]);
    }
}

<?php

namespace App\Models;

use App\Enums\AppointmentStatus;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\AppointmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'patient_id',
    'doctor_id',
    'created_by_user_id',
    'starts_at',
    'ends_at',
    'status',
    'reason',
    'cancellation_reason',
])]
class Appointment extends Model
{
    /** @use HasFactory<AppointmentFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'status' => AppointmentStatus::class,
        ];
    }

    /**
     * Fin del bloque más la tolerancia configurada, en la zona de la clínica.
     */
    public function expiryThreshold(): CarbonImmutable
    {
        $timezone = (string) config('app.timezone', 'America/La_Paz');
        $graceMinutes = max(0, (int) config('sigcm.appointments.expiry_grace_minutes', 120));

        return CarbonImmutable::instance($this->ends_at)
            ->setTimezone($timezone)
            ->addMinutes($graceMinutes);
    }

    /**
     * Una cita sigue activa si está dentro del flujo y no superó la tolerancia.
     */
    public function isPastTolerance(?CarbonInterface $moment = null): bool
    {
        $moment ??= CarbonImmutable::now((string) config('app.timezone', 'America/La_Paz'));

        return $this->status->isActive() && $moment->greaterThan($this->expiryThreshold());
    }

    public function isExpired(): bool
    {
        return $this->status === AppointmentStatus::Expired;
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'patient_id');
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'doctor_id');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function reschedules(): HasMany
    {
        return $this->hasMany(AppointmentReschedule::class, 'appointment_id');
    }

    public function medicalConsultation(): HasOne
    {
        return $this->hasOne(MedicalConsultation::class, 'appointment_id');
    }

    public function followUpPlans(): HasMany
    {
        return $this->hasMany(FollowUpPlan::class, 'appointment_id');
    }
}

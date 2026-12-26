<?php

namespace App\Models;

use App\Enums\AppointmentStatus;
use App\Enums\FollowUpStatus;
use Database\Factories\FollowUpPlanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $originating_consultation_id
 * @property int|null $episode_id
 * @property int|null $appointment_id
 * @property int|null $resulting_consultation_id
 * @property Carbon|null $due_at
 * @property string|null $goal
 * @property FollowUpStatus $status
 */
#[Fillable([
    'originating_consultation_id',
    'episode_id',
    'appointment_id',
    'resulting_consultation_id',
    'due_at',
    'goal',
    'status',
])]
class FollowUpPlan extends Model
{
    /** @use HasFactory<FollowUpPlanFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'due_at' => 'datetime',
            'status' => FollowUpStatus::class,
        ];
    }

    /**
     * La cita cancelada o perdida queda enlazada hasta que se elija otro turno.
     * Un vencimiento requiere regularizar la misma cita, sin inferir inasistencia.
     */
    public static function syncAppointmentStatus(Appointment $appointment): void
    {
        $status = match ($appointment->currentStatus()) {
            AppointmentStatus::Cancelled => FollowUpStatus::Pending,
            AppointmentStatus::NoShow => FollowUpStatus::Missed,
            default => null,
        };

        if ($status === null && $appointment->currentStatus()->isActive()
            && in_array($appointment->getOriginal('status'), [AppointmentStatus::Cancelled, AppointmentStatus::NoShow], true)) {
            $status = FollowUpStatus::Scheduled;
        }

        if ($status !== null) {
            $appointment->followUpPlans()
                ->whereNull('resulting_consultation_id')
                ->whereIn('status', [FollowUpStatus::Scheduled, FollowUpStatus::Pending, FollowUpStatus::Missed])
                ->update(['status' => $status]);
        }
    }

    public function canScheduleControl(): bool
    {
        if ($this->resulting_consultation_id !== null) {
            return false;
        }

        if ($this->appointment_id === null) {
            return $this->status === FollowUpStatus::Pending;
        }

        // También recupera planes anteriores que quedaron programados con cita anulada.
        return in_array($this->status, [FollowUpStatus::Pending, FollowUpStatus::Missed, FollowUpStatus::Scheduled], true)
            && in_array($this->appointment?->status, [AppointmentStatus::Cancelled, AppointmentStatus::NoShow], true)
            && $this->appointment->medicalConsultation === null;
    }

    public function canAttendControl(): bool
    {
        $appointment = $this->appointment;

        return $this->status === FollowUpStatus::Scheduled
            && $this->resulting_consultation_id === null
            && $appointment !== null
            && $appointment->status->isActive()
            && ! $appointment->isPastTolerance()
            && $appointment->medicalConsultation === null;
    }

    /**
     * @return BelongsTo<MedicalConsultation, $this>
     */
    public function originatingConsultation(): BelongsTo
    {
        return $this->belongsTo(MedicalConsultation::class, 'originating_consultation_id');
    }

    /**
     * @return BelongsTo<CareEpisode, $this>
     */
    public function episode(): BelongsTo
    {
        return $this->belongsTo(CareEpisode::class, 'episode_id');
    }

    /**
     * @return BelongsTo<Appointment, $this>
     */
    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class, 'appointment_id');
    }

    /**
     * @return BelongsTo<MedicalConsultation, $this>
     */
    public function resultingConsultation(): BelongsTo
    {
        return $this->belongsTo(MedicalConsultation::class, 'resulting_consultation_id');
    }
}

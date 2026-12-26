<?php

namespace App\Models;

use App\Enums\ConsultationStatus;
use Database\Factories\MedicalConsultationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $patient_id
 * @property int $doctor_id
 * @property int|null $appointment_id
 * @property int|null $registered_by_user_id
 * @property Carbon $occurred_at
 * @property ConsultationStatus $status
 * @property string $chief_complaint
 * @property string|null $subjective
 * @property string|null $objective
 * @property string|null $assessment
 * @property string|null $plan
 * @property Carbon|null $signed_at
 * @property-read ?object $pivot
 */
#[Fillable([
    'patient_id',
    'doctor_id',
    'appointment_id',
    'registered_by_user_id',
    'occurred_at',
    'status',
    'chief_complaint',
    'subjective',
    'objective',
    'assessment',
    'plan',
    'signed_at',
])]
class MedicalConsultation extends Model
{
    /** @use HasFactory<MedicalConsultationFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'signed_at' => 'datetime',
            'status' => ConsultationStatus::class,
        ];
    }

    /**
     * @return BelongsTo<Patient, $this>
     */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'patient_id');
    }

    /**
     * @return BelongsTo<Doctor, $this>
     */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'doctor_id');
    }

    /**
     * @return BelongsTo<Appointment, $this>
     */
    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class, 'appointment_id');
    }

    /**
     * Usuario que registró o firmó la consulta (para detectar firma delegada).
     *
     * @return BelongsTo<User, $this>
     */
    public function registeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by_user_id');
    }

    /**
     * Indica si la consulta fue registrada/firmada por un usuario distinto al médico tratante.
     */
    public function isRegisteredOnBehalf(): bool
    {
        return $this->registered_by_user_id !== null
            && $this->doctor !== null
            && (int) $this->registered_by_user_id !== (int) ($this->doctor->user_id ?? 0);
    }

    /**
     * Leyenda legible «Registrado por X a nombre de Y» cuando hubo firma delegada.
     */
    public function registeredOnBehalfLabel(): ?string
    {
        if (! $this->isRegisteredOnBehalf() || $this->registeredBy === null || $this->doctor === null) {
            return null;
        }

        return (string) __('sigcm.consultation.registered_on_behalf', [
            'actor' => $this->registeredBy->name,
            'doctor' => $this->doctor->full_name,
        ]);
    }

    /**
     * @return HasOne<ClinicalRecord, $this>
     */
    public function openedClinicalRecord(): HasOne
    {
        return $this->hasOne(ClinicalRecord::class, 'opened_from_consultation_id');
    }

    /**
     * @return BelongsToMany<CareEpisode, $this>
     */
    public function careEpisodes(): BelongsToMany
    {
        return $this->belongsToMany(
            CareEpisode::class,
            'episode_consultations',
            'consultation_id',
            'episode_id'
        )->withPivot(['relation_type', 'created_at']);
    }

    /**
     * @return HasMany<CareEpisode, $this>
     */
    public function openedEpisodes(): HasMany
    {
        return $this->hasMany(CareEpisode::class, 'opening_consultation_id');
    }

    /**
     * @return HasMany<FollowUpPlan, $this>
     */
    public function originatedFollowUpPlans(): HasMany
    {
        return $this->hasMany(FollowUpPlan::class, 'originating_consultation_id');
    }

    /**
     * @return HasMany<ConsultationAmendment, $this>
     */
    public function amendments(): HasMany
    {
        return $this->hasMany(ConsultationAmendment::class, 'consultation_id');
    }

    /**
     * @return HasMany<ConsultationDiagnosis, $this>
     */
    public function diagnoses(): HasMany
    {
        return $this->hasMany(ConsultationDiagnosis::class, 'consultation_id');
    }

    /**
     * @return HasMany<ClinicalObservation, $this>
     */
    public function observations(): HasMany
    {
        return $this->hasMany(ClinicalObservation::class, 'consultation_id');
    }

    /**
     * @return HasMany<Prescription, $this>
     */
    public function prescriptions(): HasMany
    {
        return $this->hasMany(Prescription::class, 'consultation_id');
    }

    /**
     * @return HasMany<ClinicalOrder, $this>
     */
    public function clinicalOrders(): HasMany
    {
        return $this->hasMany(ClinicalOrder::class, 'consultation_id');
    }

    /**
     * @return HasMany<Referral, $this>
     */
    public function referrals(): HasMany
    {
        return $this->hasMany(Referral::class, 'consultation_id');
    }

    /**
     * @return HasMany<ClinicalDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(ClinicalDocument::class, 'consultation_id');
    }

    /**
     * @return HasMany<CarePlan, $this>
     */
    public function carePlans(): HasMany
    {
        return $this->hasMany(CarePlan::class, 'created_from_consultation_id');
    }

    /** @return HasMany<PatientConsent, $this> */
    public function consents(): HasMany
    {
        return $this->hasMany(PatientConsent::class, 'consultation_id');
    }
}

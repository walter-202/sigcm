<?php

namespace App\Models;

use App\Enums\DocumentType;
use App\Enums\Sex;
use Database\Factories\PatientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Walter\Cobros\Models\Concerns\Billable;

/**
 * @property int $id
 * @property string $first_names
 * @property string $last_names
 * @property string|null $document_type
 * @property string|null $document_number
 * @property Carbon|null $birth_date
 * @property string|null $sex
 * @property string|null $address
 * @property string|null $phone
 * @property string|null $email
 * @property string|null $emergency_contact_name
 * @property string|null $emergency_contact_phone
 * @property Carbon|null $privacy_consent_at
 * @property int|null $privacy_consent_by_user_id
 * @property bool $is_active
 * @property-read string $full_name
 * @property-read int|null $age
 * @property-read DocumentType|null $document_type_value
 * @property-read Sex|null $sex_value
 * @property-read string $privacy_consent_summary
 * @property-read User|null $privacy_consent_by
 */
#[Fillable([
    'first_names',
    'last_names',
    'document_type',
    'document_number',
    'birth_date',
    'sex',
    'address',
    'phone',
    'email',
    'emergency_contact_name',
    'emergency_contact_phone',
    'privacy_consent_at',
    'privacy_consent_by_user_id',
    'is_active',
])]
class Patient extends Model
{
    use Billable;

    /** @use HasFactory<PatientFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'birth_date' => 'date',
            'privacy_consent_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Nombre completo del paciente.
     */
    protected function fullName(): Attribute
    {
        return Attribute::make(
            get: fn (): string => trim("{$this->first_names} {$this->last_names}"),
        );
    }

    /**
     * Edad actual en años; `null` si no se registró la fecha de nacimiento.
     */
    protected function age(): Attribute
    {
        return Attribute::make(
            get: fn (): ?int => $this->birth_date === null ? null : (int) $this->birth_date->diffInYears(now()),
        );
    }

    /**
     * Tipo de documento como enum, para formularios y presentación.
     */
    protected function documentTypeValue(): Attribute
    {
        return Attribute::make(
            get: fn (): ?DocumentType => DocumentType::tryFrom((string) $this->document_type),
        );
    }

    /**
     * Sexo como enum, para formularios y presentación.
     */
    protected function sexValue(): Attribute
    {
        return Attribute::make(
            get: fn (): ?Sex => Sex::tryFrom((string) $this->sex),
        );
    }

    /**
     * Consentimiento de datos personales registrado por un usuario.
     */
    public function hasPrivacyConsent(): bool
    {
        return $this->privacy_consent_at !== null;
    }

    /**
     * Texto legible del estado del consentimiento, para la ficha y el formulario.
     *
     * Se calcula desde el registro para que cualquier repintado muestre el
     * estado vigente sin depender de la hidratación del formulario.
     */
    protected function privacyConsentSummary(): Attribute
    {
        return Attribute::make(
            get: fn (): string => $this->privacy_consent_at === null
                ? (string) __('sigcm.patients.form.consent_missing')
                : (string) __('sigcm.patients.form.consent_registered_at', [
                    'date' => $this->privacy_consent_at->format('d/m/Y H:i'),
                    'user' => $this->privacyConsentBy->name ?? __('sigcm.ui.audit.system_actor'),
                ]),
        );
    }

    /**
     * Usuario que registró el consentimiento.
     *
     * @return BelongsTo<User, $this>
     */
    public function privacyConsentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'privacy_consent_by_user_id');
    }

    /**
     * @return HasMany<Appointment, $this>
     */
    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class, 'patient_id');
    }

    /**
     * @return HasMany<MedicalConsultation, $this>
     */
    public function medicalConsultations(): HasMany
    {
        return $this->hasMany(MedicalConsultation::class, 'patient_id');
    }

    /**
     * @return HasOne<ClinicalRecord, $this>
     */
    public function clinicalRecord(): HasOne
    {
        return $this->hasOne(ClinicalRecord::class, 'patient_id');
    }

    /**
     * @return HasMany<PatientCondition, $this>
     */
    public function conditions(): HasMany
    {
        return $this->hasMany(PatientCondition::class, 'patient_id');
    }

    /**
     * @return HasMany<PatientAllergy, $this>
     */
    public function allergies(): HasMany
    {
        return $this->hasMany(PatientAllergy::class, 'patient_id');
    }

    /**
     * @return HasMany<PatientMedication, $this>
     */
    public function medications(): HasMany
    {
        return $this->hasMany(PatientMedication::class, 'patient_id');
    }

    /**
     * @return HasMany<ClinicalDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(ClinicalDocument::class, 'patient_id');
    }

    /**
     * @return HasManyThrough<FollowUpPlan, MedicalConsultation, $this>
     */
    public function followUpPlans(): HasManyThrough
    {
        return $this->hasManyThrough(
            FollowUpPlan::class,
            MedicalConsultation::class,
            'patient_id',
            'originating_consultation_id'
        );
    }

    /**
     * @return HasManyThrough<Prescription, MedicalConsultation, $this>
     */
    public function prescriptions(): HasManyThrough
    {
        return $this->hasManyThrough(
            Prescription::class,
            MedicalConsultation::class,
            'patient_id',
            'consultation_id'
        );
    }

    /**
     * @return HasManyThrough<ClinicalOrder, MedicalConsultation, $this>
     */
    public function clinicalOrders(): HasManyThrough
    {
        return $this->hasManyThrough(
            ClinicalOrder::class,
            MedicalConsultation::class,
            'patient_id',
            'consultation_id'
        );
    }

    /**
     * @return HasManyThrough<Referral, MedicalConsultation, $this>
     */
    public function referrals(): HasManyThrough
    {
        return $this->hasManyThrough(
            Referral::class,
            MedicalConsultation::class,
            'patient_id',
            'consultation_id'
        );
    }

    /** @return HasMany<PatientConsent, $this> */
    public function consents(): HasMany
    {
        return $this->hasMany(PatientConsent::class, 'patient_id');
    }
}

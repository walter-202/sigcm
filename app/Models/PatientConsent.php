<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $patient_id
 * @property int|null $consultation_id
 * @property int|null $clinical_order_id
 * @property int $consent_template_id
 * @property int $template_version
 * @property string $consent_type
 * @property string $signer
 * @property string|null $representative_document
 * @property string|null $representative_name
 * @property string|null $relationship
 * @property int|null $clinical_document_id
 * @property Carbon $signed_at
 * @property bool $paper_signed
 * @property int $recorded_by
 * @property int|null $revoked_by
 * @property Carbon|null $revoked_at
 * @property string|null $revocation_reason
 */
#[Fillable([
    'patient_id', 'consultation_id', 'clinical_order_id', 'consent_template_id', 'template_version',
    'consent_type', 'signer', 'representative_name', 'representative_document', 'relationship',
    'signed_at', 'paper_signed', 'clinical_document_id', 'recorded_by',
])]
#[Hidden(['representative_name', 'representative_document', 'relationship', 'revocation_reason'])]
class PatientConsent extends Model
{
    public const UPDATED_AT = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['signed_at' => 'datetime', 'paper_signed' => 'boolean', 'revoked_at' => 'datetime'];
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'patient_id');
    }

    /** @return BelongsTo<MedicalConsultation, $this> */
    public function consultation(): BelongsTo
    {
        return $this->belongsTo(MedicalConsultation::class, 'consultation_id');
    }

    /** @return BelongsTo<ClinicalOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ClinicalOrder::class, 'clinical_order_id');
    }

    /** @return BelongsTo<ConsentTemplate, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(ConsentTemplate::class, 'consent_template_id');
    }

    /** @return BelongsTo<ClinicalDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(ClinicalDocument::class, 'clinical_document_id');
    }

    /** @return BelongsTo<User, $this> */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** @return BelongsTo<User, $this> */
    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }
}

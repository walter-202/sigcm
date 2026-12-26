<?php

namespace App\Models;

use Database\Factories\ClinicalDocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $patient_id
 * @property int|null $consultation_id
 * @property int|null $uploaded_by_user_id
 * @property string $document_type
 * @property string|null $storage_disk
 * @property string|null $sha256
 * @property int|null $size_bytes
 * @property string $storage_path
 * @property string|null $mime_type
 * @property Carbon|null $uploaded_at
 * @property Carbon|null $created_at
 */
#[Fillable([
    'patient_id',
    'consultation_id',
    'uploaded_by_user_id',
    'document_type',
    'storage_path',
    'storage_disk',
    'sha256',
    'size_bytes',
    'mime_type',
    'uploaded_at',
    'created_at',
])]
class ClinicalDocument extends Model
{
    /** @use HasFactory<ClinicalDocumentFactory> */
    use HasFactory;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'uploaded_at' => 'datetime',
            'created_at' => 'datetime',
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
     * @return BelongsTo<MedicalConsultation, $this>
     */
    public function consultation(): BelongsTo
    {
        return $this->belongsTo(MedicalConsultation::class, 'consultation_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }
}

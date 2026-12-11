<?php

namespace App\Models;

use Database\Factories\PrescriptionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $consultation_id
 * @property int|null $supersedes_prescription_id
 * @property string $status
 * @property Carbon|null $issued_at
 * @property string|null $notes
 * @property Carbon|null $created_at
 */
#[Fillable([
    'consultation_id',
    'supersedes_prescription_id',
    'status',
    'issued_at',
    'notes',
    'created_at',
])]
class Prescription extends Model
{
    /** @use HasFactory<PrescriptionFactory> */
    use HasFactory;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<MedicalConsultation, $this>
     */
    public function consultation(): BelongsTo
    {
        return $this->belongsTo(MedicalConsultation::class, 'consultation_id');
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function supersededPrescription(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_prescription_id');
    }

    /**
     * @return HasOne<self, $this>
     */
    public function replacementPrescription(): HasOne
    {
        return $this->hasOne(self::class, 'supersedes_prescription_id');
    }

    /**
     * @return HasMany<PrescriptionItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PrescriptionItem::class, 'prescription_id');
    }
}

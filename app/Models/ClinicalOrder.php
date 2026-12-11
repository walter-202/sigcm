<?php

namespace App\Models;

use Database\Factories\ClinicalOrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $consultation_id
 * @property string $order_type
 * @property string $title
 * @property string $status
 * @property string|null $priority
 * @property Carbon|null $ordered_at
 * @property Carbon|null $created_at
 */
#[Fillable([
    'consultation_id',
    'order_type',
    'title',
    'status',
    'priority',
    'ordered_at',
    'created_at',
])]
class ClinicalOrder extends Model
{
    /** @use HasFactory<ClinicalOrderFactory> */
    use HasFactory;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ordered_at' => 'datetime',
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
     * @return HasMany<DiagnosticReport, $this>
     */
    public function diagnosticReports(): HasMany
    {
        return $this->hasMany(DiagnosticReport::class, 'clinical_order_id');
    }
}

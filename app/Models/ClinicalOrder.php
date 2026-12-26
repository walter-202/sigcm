<?php

namespace App\Models;

use Database\Factories\ClinicalOrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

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

    /** @return HasMany<PatientConsent, $this> */
    public function consents(): HasMany
    {
        return $this->hasMany(PatientConsent::class, 'clinical_order_id');
    }

    /** Al completar, comparte el bloqueo del ajuste con el control de PostgreSQL. */
    public function requiresConsent(): bool
    {
        $payload = DB::table('settings')->where('group', 'patients')->where('name', 'consent_required_order_types')
            ->sharedLock()->value('payload');

        return $payload !== null && in_array($this->order_type, json_decode($payload, true, flags: JSON_THROW_ON_ERROR), true);
    }

    public function hasCurrentConsent(): bool
    {
        return (bool) DB::scalar('SELECT sigcm_order_consent_valid(?, ?)', [$this->id, $this->consultation_id]);
    }
}

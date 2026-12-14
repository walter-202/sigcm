<?php

declare(strict_types=1);

namespace App\Models;

use App\Data\Clinical\VitalSignAssessment;
use App\Support\Clinical\VitalSignEvaluator;
use Database\Factories\ClinicalObservationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $consultation_id
 * @property string $code
 * @property float|string|null $value_number
 * @property string|null $value_text
 * @property string|null $unit_code
 * @property Carbon $observed_at
 * @property Carbon $created_at
 * @property-read ObservationCode|null $observationCode
 */
#[Fillable([
    'consultation_id',
    'code',
    'value_number',
    'value_text',
    'unit_code',
    'observed_at',
    'created_at',
])]
class ClinicalObservation extends Model
{
    /** @use HasFactory<ClinicalObservationFactory> */
    use HasFactory;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'value_number' => 'decimal:3',
            'observed_at' => 'datetime',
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
     * @return BelongsTo<ObservationCode, $this>
     */
    public function observationCode(): BelongsTo
    {
        return $this->belongsTo(ObservationCode::class, 'code', 'code');
    }

    public function codeLabel(): string
    {
        $relationLabel = $this->getRelationValue('observationCode');

        if ($relationLabel instanceof ObservationCode) {
            return $relationLabel->label;
        }

        return app(VitalSignEvaluator::class)->labelFor((string) $this->code);
    }

    public function formattedValue(): string
    {
        if ($this->value_text !== null && $this->value_text !== '') {
            return $this->value_text;
        }

        if ($this->value_number === null) {
            return '-';
        }

        return app(VitalSignEvaluator::class)->formatNumber((float) $this->value_number);
    }

    public function assessment(): VitalSignAssessment
    {
        return app(VitalSignEvaluator::class)->evaluateObservation($this);
    }
}

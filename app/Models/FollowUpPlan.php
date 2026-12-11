<?php

namespace App\Models;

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
 * @property Carbon $due_at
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

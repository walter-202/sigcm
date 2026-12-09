<?php

declare(strict_types=1);

namespace App\Actions\Clinical;

use App\Models\CareEpisode;
use App\Models\CarePlan;
use App\Models\CarePlanActivity;
use Illuminate\Support\Facades\DB;

/**
 * Registra un plan de cuidado terapéutico y sus actividades para un episodio clínico.
 */
final class CrearPlanDeCuidado
{
    /**
     * @param  array<int, array{description: string, status?: string, due_at?: string|null}>  $activities
     */
    public function handle(
        CareEpisode $episode,
        int $consultationId,
        string $objective,
        array $activities,
    ): CarePlan {
        return DB::transaction(static function () use ($episode, $consultationId, $objective, $activities): CarePlan {
            $plan = CarePlan::query()->create([
                'episode_id' => $episode->id,
                'created_from_consultation_id' => $consultationId,
                'status' => 'active',
                'objective' => $objective,
                'created_at' => now(),
            ]);

            foreach ($activities as $activity) {
                CarePlanActivity::query()->create([
                    'care_plan_id' => $plan->id,
                    'description' => (string) $activity['description'],
                    'status' => (string) ($activity['status'] ?? 'pending'),
                    'due_at' => $activity['due_at'] ?? null,
                    'created_at' => now(),
                ]);
            }

            return $plan;
        });
    }
}

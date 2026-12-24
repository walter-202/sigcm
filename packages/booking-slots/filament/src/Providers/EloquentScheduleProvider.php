<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Providers;

use BookingSlots\Core\Contracts\ScheduleProvider;
use BookingSlots\Core\Data\ScheduleRule;
use BookingSlots\Filament\Models\ResourceSchedule;
use Illuminate\Database\Eloquent\Builder;

/**
 * Implementación Eloquent de `ScheduleProvider` sobre `booking_slots_schedules`.
 *
 * Devuelve los horarios del recurso, propios del ámbito y los globales (sin ámbito);
 * el motor filtra por día de la semana y vigencia.
 */
final class EloquentScheduleProvider implements ScheduleProvider
{
    /**
     * @param  class-string<ResourceSchedule>  $model
     */
    public function __construct(private readonly string $model = ResourceSchedule::class) {}

    /** @return list<ScheduleRule> */
    public function rulesFor(int|string $resourceId, int|string|null $scopeId): array
    {
        $rules = $this->query()
            ->forResource($resourceId, $scopeId)
            ->orderBy('day_of_week')
            ->orderBy('start_time')
            ->get();

        return array_values(array_map(
            static fn (ResourceSchedule $schedule): ScheduleRule => $schedule->toScheduleRule($scopeId),
            $rules->all(),
        ));
    }

    /** @return Builder<ResourceSchedule> */
    private function query(): Builder
    {
        /** @var Builder<ResourceSchedule> $query */
        $query = $this->model::query();

        return $query;
    }
}

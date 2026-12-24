<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Providers;

use BookingSlots\Core\Contracts\HolidayProvider;
use BookingSlots\Core\Data\ScheduleException as ScheduleExceptionData;
use BookingSlots\Filament\Models\ScheduleException;
use Illuminate\Database\Eloquent\Builder;

/**
 * Implementación Eloquent de `HolidayProvider` sobre `booking_slots_exceptions`.
 *
 * Devuelve las excepciones que tocan el rango; el motor decide cuáles aplican al recurso y
 * ámbito de cada consulta con `ScheduleException::appliesTo()`.
 */
final class EloquentHolidayProvider implements HolidayProvider
{
    /**
     * @param  class-string<ScheduleException>  $model
     */
    public function __construct(private readonly string $model = ScheduleException::class) {}

    /** @return list<ScheduleExceptionData> */
    public function between(string $fromDate, string $toDate): array
    {
        $exceptions = $this->query()
            ->overlappingDates($fromDate, $toDate)
            ->orderBy('starts_on')
            ->get();

        return array_values(array_map(
            static fn (ScheduleException $exception): ScheduleExceptionData => $exception->toScheduleException(),
            $exceptions->all(),
        ));
    }

    /** @return Builder<ScheduleException> */
    private function query(): Builder
    {
        /** @var Builder<ScheduleException> $query */
        $query = $this->model::query();

        return $query;
    }
}

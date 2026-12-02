<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Models;

use BookingSlots\Core\Data\ScheduleRule as ScheduleRuleData;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Horario semanal de un recurso agendable dentro de un ámbito.
 *
 * Si `scope_id` es nulo el horario aplica a cualquier ámbito (sede, clínica, tenant):
 * el provider lo entrega al motor con el ámbito de la consulta.
 *
 * @property int|string $resource_id
 * @property string $resource_type
 * @property int|string|null $scope_id
 * @property string|null $scope_type
 * @property int $day_of_week 1 = lunes ... 7 = domingo
 * @property string $start_time 'H:i'
 * @property string $end_time 'H:i'
 * @property int|null $slot_minutes
 * @property int $capacity
 * @property \Illuminate\Support\Carbon|null $valid_from
 * @property \Illuminate\Support\Carbon|null $valid_until
 */
class ResourceSchedule extends Model
{
    protected $table = 'booking_slots_schedules';

    public const MIN_SLOT_MINUTES = 5;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'day_of_week' => 'integer',
            'slot_minutes' => 'integer',
            'capacity' => 'integer',
            'valid_from' => 'date',
            'valid_until' => 'date',
        ];
    }

    /**
     * Convierte el registro en la regla del motor.
     *
     * Un horario sin `scope_id` vale para cualquier ámbito (`$fallbackScopeId`), que es lo que
     * consulta el motor: así un horario «global» del recurso no se pierde al pedir una sede.
     */
    public function toScheduleRule(int|string|null $fallbackScopeId = null): ScheduleRuleData
    {
        return new ScheduleRuleData(
            resourceId: $this->resource_id,
            scopeId: $this->scope_id ?? $fallbackScopeId,
            dayOfWeek: $this->day_of_week,
            startTime: self::toHi((string) $this->start_time),
            endTime: self::toHi((string) $this->end_time),
            slotMinutes: $this->slot_minutes,
            capacity: $this->capacity,
            validFrom: $this->valid_from?->format('Y-m-d'),
            validUntil: $this->valid_until?->format('Y-m-d'),
        );
    }

    /** @param Builder<self> $query */
    public function scopeForResource(Builder $query, int|string $resourceId, int|string|null $scopeId): void
    {
        $query
            ->where('resource_id', $resourceId)
            ->where(static function (Builder $query) use ($scopeId): void {
                $query->whereNull('scope_id');

                if ($scopeId !== null) {
                    $query->orWhere('scope_id', $scopeId);
                }
            });
    }

    /** @param Builder<self> $query */
    public function scopeOnDay(Builder $query, int $isoDayOfWeek): void
    {
        $query->where('day_of_week', $isoDayOfWeek);
    }

    public static function toHi(string $time): string
    {
        return substr($time, 0, 5);
    }
}

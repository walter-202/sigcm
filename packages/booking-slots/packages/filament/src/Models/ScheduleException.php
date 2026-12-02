<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Models;

use BookingSlots\Core\Data\ScheduleException as ScheduleExceptionData;
use BookingSlots\Core\Enums\ExceptionKind;
use BookingSlots\Core\Enums\ExceptionScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Feriado, ausencia, cierre parcial o atención extra.
 *
 * `starts_on`/`ends_on` son un rango inclusivo (fin nulo = un solo día). Sin horas = todo el día.
 * `scope_level` decide el alcance: global, por ámbito (sede) o por recurso (médico, servicio).
 *
 * @property string $scope_level
 * @property int|string|null $scope_id
 * @property string|null $scope_type
 * @property int|string|null $resource_id
 * @property string|null $resource_type
 * @property ExceptionKind $kind
 * @property \Illuminate\Support\Carbon $starts_on
 * @property \Illuminate\Support\Carbon|null $ends_on
 * @property string|null $starts_at 'H:i'
 * @property string|null $ends_at 'H:i'
 * @property string|null $reason
 */
class ScheduleException extends Model
{
    protected $table = 'booking_slots_exceptions';

    protected $guarded = [];

    public const SCOPE_GLOBAL = 'global';

    public const SCOPE_SCOPE = 'scope';

    public const SCOPE_RESOURCE = 'resource';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind' => ExceptionKind::class,
            'starts_on' => 'date',
            'ends_on' => 'date',
        ];
    }

    public function toScheduleException(): ScheduleExceptionData
    {
        return new ScheduleExceptionData(
            scope: match ($this->scope_level) {
                self::SCOPE_SCOPE => ExceptionScope::Scope,
                self::SCOPE_RESOURCE => ExceptionScope::Resource,
                default => ExceptionScope::Global,
            },
            kind: $this->kind,
            date: $this->starts_on->format('Y-m-d'),
            dateTo: $this->ends_on?->format('Y-m-d'),
            scopeId: $this->scope_id,
            resourceId: $this->resource_id,
            startTime: $this->starts_at === null ? null : ResourceSchedule::toHi($this->starts_at),
            endTime: $this->ends_at === null ? null : ResourceSchedule::toHi($this->ends_at),
            reason: $this->reason,
        );
    }

    /**
     * Excepciones que tocan el rango pedido (inclusive). Sin `ends_on` la excepción dura
     * solo el día de `starts_on`, igual que en `ScheduleException` del motor.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOverlappingDates(Builder $query, string $fromDate, string $toDate): void
    {
        $query
            ->whereDate('starts_on', '<=', $toDate)
            ->whereRaw('COALESCE(ends_on, starts_on) >= ?', [$fromDate]);
    }
}

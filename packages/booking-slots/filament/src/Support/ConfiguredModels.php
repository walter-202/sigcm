<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Support;

use BookingSlots\Filament\Models\ResourceSchedule;
use BookingSlots\Filament\Models\ScheduleException;
use BookingSlots\Filament\Models\ServiceDuration;
use RuntimeException;

/**
 * Modelos configurados para las tablas genéricas (`booking-slots.models`).
 *
 * La app puede apuntar a sus propias subclases; se valida en el arranque para no fallar
 * más tarde con un error de método inexistente.
 */
final class ConfiguredModels
{
    /** @return class-string<ResourceSchedule> */
    public static function schedule(): string
    {
        return self::resolve('schedule', ResourceSchedule::class);
    }

    /** @return class-string<ScheduleException> */
    public static function exception(): string
    {
        return self::resolve('exception', ScheduleException::class);
    }

    /** @return class-string<ServiceDuration> */
    public static function serviceDuration(): string
    {
        return self::resolve('service_duration', ServiceDuration::class);
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  class-string<TModel>  $default
     * @return class-string<TModel>
     */
    private static function resolve(string $key, string $default): string
    {
        $configured = config("booking-slots.models.{$key}");
        $model = is_string($configured) && $configured !== '' ? $configured : $default;

        if (! is_a($model, $default, allow_string: true)) {
            throw new RuntimeException("El modelo configurado [{$model}] debe extender [{$default}].");
        }

        return $model;
    }
}

<?php

declare(strict_types=1);
use BookingSlots\Filament\Models\ResourceSchedule;
use BookingSlots\Filament\Models\ScheduleException;
use BookingSlots\Filament\Models\ServiceDuration;

/*
 * Configuración del plugin de agenda (booking-slots/filament).
 *
 * Todos los valores se pueden sobrescribir por panel con BookingSlotsPlugin::make()->...
 * (y aceptan closures). El archivo es el respaldo para lo que se usa fuera de un panel
 * (jobs, comandos, pruebas) y para las apps que quieren fijar valores una sola vez.
 */
return [
    /*
     * Duración por defecto de un turno, en minutos, cuando ni el servicio ni el recurso
     * definen una. Es la última de la cadena (servicio > recurso > este valor).
     */
    'default_slot_duration' => 30,

    /*
     * Duraciones permitidas. Vacío = cualquiera. `DurationResolver` rechaza una duración
     * fuera de esta lista con `InvalidSlotDuration`.
     */
    'allowed_durations' => [15, 20, 30, 45, 60],

    /*
     * Zona horaria de la agenda. Las horas se guardan en UTC; la zona solo se usa para
     * mostrar y para interpretar fechas/horas de pared. Si la app es multi-sede, conviene
     * fijarla por panel con ->timezone(fn () => ...).
     */
    'timezone' => env('BOOKING_SLOTS_TIMEZONE', 'UTC'),

    /*
     * Anticipación mínima para reservar, en minutos. Un turno que empieza antes de
     * `ahora + min_lead_minutes` se considera pasado.
     */
    'min_lead_minutes' => 0,

    /*
     * Sugerencias de `SlotFinder::nextAvailable()`: cuántos horarios y hasta cuántos días
     * hacia adelante buscar cuando el turno elegido ya no está libre.
     */
    'next_available' => [
        'limit' => 3,
        'max_days' => 14,
    ],

    /*
     * Modelo Eloquent del servicio, usado por `SlotPicker::durationService()` para leer la
     * duración por servicio. Debe tener un atributo `duration_minutes` o `minutes`.
     * Null = la app resuelve la duración con `->duration(fn () => ...)`.
     */
    'service_model' => null,

    /*
     * Modelos Eloquent de las tablas genéricas opcionales. Cámbialos si la app publica las
     * migraciones y extiende los modelos (por ejemplo, para añadir relaciones o scopes).
     * Los providers Eloquent los usan por defecto.
     */
    'models' => [
        'schedule' => ResourceSchedule::class,
        'exception' => ScheduleException::class,
        'service_duration' => ServiceDuration::class,
    ],

    /*
     * Recursos del panel. Se registran solo si el panel llama a
     * BookingSlotsPlugin::make()->schedules() / ->holidays() / ->serviceDurations().
     * Aquí puedes desactivarlos para todas las apps (por ejemplo, si tienen sus pantallas).
     */
    'resources' => [
        'schedules' => true,
        'holidays' => true,
        'service_durations' => true,
    ],
];

<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Duración de turno por servicio (prioridad sobre la del recurso y la del plugin).
 *
 * @property int|string $service_id
 * @property string $service_type
 * @property int $minutes
 */
class ServiceDuration extends Model
{
    protected $table = 'booking_slots_service_durations';

    protected $guarded = [];

    protected $casts = [
        'minutes' => 'integer',
    ];
}

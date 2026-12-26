<?php

declare(strict_types=1);

namespace App\Settings;

use App\Settings\Casts\NestedArrayCast;
use App\Support\Appointments\Contracts\ClinicHoursProvider;
use Spatie\LaravelSettings\Settings;

/**
 * Reglas configurables de agenda (#35).
 *
 * `openings` conserva la forma del horario de atención que ya administraba
 * «Horario de atención»: un arreglo de 7 días ISO-8601 con sus tramos, para que
 * el contrato de {@see ClinicHoursProvider}
 * no cambie.
 */
class AgendaSettings extends Settings
{
    /**
     * Duración estándar de una cita nueva, en minutos.
     */
    public int $slot_minutes = 30;

    /**
     * Duraciones ofrecidas en el panel.
     *
     * @var list<int>
     */
    public array $allowed_slot_minutes = [30, 45];

    /**
     * Minutos de tolerancia tras `ends_at` antes de vencer una cita activa.
     */
    public int $expiry_grace_minutes = 60;

    /**
     * Anticipación mínima, en minutos, para reservar una cita.
     */
    public int $min_booking_lead_minutes = 0;

    /**
     * Anticipación máxima, en días, para reservar una cita.
     */
    public int $max_booking_lead_days = 90;

    /**
     * Horario semanal: índice ISO-8601 (1 = lunes) con sus tramos, cada tramo
     * con `opens_at` y `closes_at` en formato H:i.
     *
     * Se declara como `array<int, array<int, array<string, string>>>` porque el
     * cast de Spatie necesita un tipo concreto; la forma final la valida
     * `ClinicScheduleSettings::fromArray()`.
     *
     * @var array<int, array<int, array<string, string>>>
     */
    public array $openings = [];

    /** @phpstan-var list<array<string, mixed>> */
    public array $doctor_windows = [];

    /** @phpstan-var list<array<string, mixed>> */
    public array $closures = [];

    public static function group(): string
    {
        return 'agenda';
    }

    /**
     * @return array<string, string>
     */
    public static function casts(): array
    {
        return [
            'openings' => NestedArrayCast::class,
            'doctor_windows' => NestedArrayCast::class,
            'closures' => NestedArrayCast::class,
        ];
    }
}

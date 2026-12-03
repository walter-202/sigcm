<?php

declare(strict_types=1);

namespace App\Settings\Casts;

use Spatie\LaravelSettings\SettingsCasts\SettingsCast;

/**
 * Cast para ajustes que guardan estructuras anidadas (como el horario semanal).
 *
 * El `ArraySettingsCast` del paquete solo sirve para listas de escalares; con
 * arrays anidados intenta construir un cast para el tipo del elemento y falla.
 * Aquí el payload se guarda tal cual, como JSON, y se valida al consumirlo con
 * `ClinicScheduleSettings::fromArray()`.
 */
final class NestedArrayCast implements SettingsCast
{
    /**
     * @return array<int|string, mixed>
     */
    public function get(mixed $payload): array
    {
        if (is_string($payload)) {
            $payload = json_decode($payload, true);
        }

        return is_array($payload) ? $payload : [];
    }

    /**
     * @return array<int|string, mixed>
     */
    public function set(mixed $payload): array
    {
        return is_array($payload) ? $payload : [];
    }
}

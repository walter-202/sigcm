<?php

declare(strict_types=1);

namespace App\Settings;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Persistencia del horario de atención.
 *
 * Guarda `ClinicScheduleSettings` como JSON en `clinic_settings` (una fila por
 * clave lógica). Si la tabla todavía no existe —por ejemplo durante una
 * migración o en una instalación parcial— devuelve el valor por defecto de
 * `config/sigcm.php` en lugar de romper la validación de citas.
 */
final class ClinicScheduleSettingsRepository
{
    public const string SETTING_KEY = 'clinic.schedule';

    public function get(): ClinicScheduleSettings
    {
        try {
            $row = DB::table('clinic_settings')->where('key', self::SETTING_KEY)->value('value');
        } catch (Throwable) {
            return ClinicScheduleSettings::defaults();
        }

        if (blank($row)) {
            return ClinicScheduleSettings::defaults();
        }

        $decoded = json_decode((string) $row, true);

        if (! is_array($decoded)) {
            return ClinicScheduleSettings::defaults();
        }

        $openings = is_array($decoded['openings'] ?? null) ? $decoded['openings'] : $decoded;

        return ClinicScheduleSettings::fromArray($openings);
    }

    public function put(ClinicScheduleSettings $settings): void
    {
        DB::table('clinic_settings')->updateOrInsert(
            ['key' => self::SETTING_KEY],
            [
                'value' => json_encode(
                    ['openings' => $settings->toArray()],
                    JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
                ),
                'updated_at' => now(),
            ],
        );
    }
}

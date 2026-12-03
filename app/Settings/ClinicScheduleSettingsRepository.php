<?php

declare(strict_types=1);

namespace App\Settings;

use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Settings;
use Throwable;

/**
 * Persistencia del horario de atención.
 *
 * Desde #35 el horario vive en `AgendaSettings::openings` (spatie/laravel-settings),
 * así que esta clase queda como fachada: mantiene el contrato que ya consumían
 * `HorarioAtencion` y `SettingsClinicHoursProvider` sin que tengan que cambiar.
 *
 * Si la tabla `settings` todavía no existe (migración a medias), cae al
 * `clinic_settings` histórico y, en último caso, a `config/sigcm.php`.
 */
final class ClinicScheduleSettingsRepository
{
    public const string SETTING_KEY = 'clinic.schedule';

    public function get(): ClinicScheduleSettings
    {
        try {
            $openings = app(AgendaSettings::class)->openings;

            if (array_filter($openings) !== []) {
                return ClinicScheduleSettings::fromArray($openings);
            }
        } catch (Throwable) {
            // Tabla de ajustes ausente: se intenta el almacenamiento histórico.
        }

        return $this->fromLegacyStorage();
    }

    public function put(ClinicScheduleSettings $settings): void
    {
        app(AgendaSettings::class)->fill([
            'openings' => $settings->toArray(),
        ])->save();

        // La caché de Spatie se escribe en `SettingsSaved`, pero si el guardado
        // ocurre dentro de una transacción revertida la clave quedaría obsoleta
        // entre pruebas: se limpia explícitamente.
        app()->forgetInstance(AgendaSettings::class);
    }

    /**
     * Lectura del almacenamiento anterior a #35.
     */
    private function fromLegacyStorage(): ClinicScheduleSettings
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
}

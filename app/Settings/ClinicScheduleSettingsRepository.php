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
        $this->ensureOpeningsProperty();

        app(AgendaSettings::class)->fill([
            'openings' => $settings->toArray(),
        ])->save();

        app()->forgetInstance(AgendaSettings::class);
    }

    /**
     * `spatie/laravel-settings` no puede guardar un grupo al que le falta una
     * propiedad; si `agenda.openings` no existe (base a medio migrar o una prueba
     * que limpió la fila) se crea con el horario por defecto.
     */
    private function ensureOpeningsProperty(): void
    {
        try {
            $exists = DB::table('settings')
                ->where('group', AgendaSettings::group())
                ->where('name', 'openings')
                ->exists();
        } catch (Throwable) {
            return;
        }

        if ($exists) {
            return;
        }

        DB::table('settings')->insert([
            'group' => AgendaSettings::group(),
            'name' => 'openings',
            'locked' => false,
            'payload' => json_encode(ClinicScheduleSettings::defaults()->toArray(), JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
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

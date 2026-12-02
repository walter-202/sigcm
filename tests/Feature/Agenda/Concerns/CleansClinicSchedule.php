<?php

declare(strict_types=1);

namespace Tests\Feature\Agenda\Concerns;

use App\Settings\ClinicScheduleSettingsRepository;
use App\Support\Appointments\Contracts\ClinicHoursProvider;
use Illuminate\Support\Facades\DB;

/**
 * Aísla el horario de atención entre pruebas.
 *
 * El horario vive en `clinic_settings` y se lee fuera de la transacción de cada
 * prueba (la pantalla de ajustes hace commit de lo suyo), así que sin limpieza
 * un caso arrastra el horario del anterior. Cada prueba arranca con el valor por
 * defecto de `config/sigcm.php` salvo que llame a `applySchedule()`.
 */
trait CleansClinicSchedule
{
    protected function resetClinicSchedule(): void
    {
        DB::table('clinic_settings')->where('key', ClinicScheduleSettingsRepository::SETTING_KEY)->delete();

        app()->forgetInstance(ClinicHoursProvider::class);
        app()->forgetInstance(ClinicScheduleSettingsRepository::class);
    }
}

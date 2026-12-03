<?php

declare(strict_types=1);

namespace Tests\Feature\Agenda\Concerns;

use App\Settings\AgendaSettings;
use App\Settings\ClinicScheduleSettings;
use App\Settings\ClinicScheduleSettingsRepository;
use App\Support\Appointments\Contracts\ClinicHoursProvider;
use App\Support\Settings\SettingsReader;
use Illuminate\Support\Facades\DB;

/**
 * Aísla el horario de atención entre pruebas.
 *
 * Desde #35 el horario vive en `settings` (`agenda.openings`) y se lee fuera de
 * la transacción de cada prueba, así que sin limpieza un caso arrastra el
 * horario del anterior. Cada prueba arranca con el valor por defecto de
 * `config/sigcm.php` salvo que llame a `applySchedule()`.
 *
 * `spatie/laravel-settings` exige que todas las propiedades del grupo existan
 * para poder guardarlas, así que en vez de borrar la fila se restaura el
 * horario por defecto.
 */
trait CleansClinicSchedule
{
    protected function resetClinicSchedule(): void
    {
        // Almacenamiento histórico (antes de #35): no debe filtrarse al respaldo.
        DB::table('clinic_settings')->where('key', ClinicScheduleSettingsRepository::SETTING_KEY)->delete();

        app()->forgetInstance(AgendaSettings::class);
        app()->forgetInstance(SettingsReader::class);
        app()->forgetInstance(ClinicScheduleSettingsRepository::class);
        app()->forgetInstance(ClinicHoursProvider::class);

        // Se reescribe el horario por defecto en lugar de borrar la fila:
        // `spatie/laravel-settings` exige que todas las propiedades del grupo
        // existan para poder guardarlo.
        $repository = app(ClinicScheduleSettingsRepository::class);
        $current = $repository->get();

        if ($current->toArray() !== ClinicScheduleSettings::defaults()->toArray()) {
            $repository->put(ClinicScheduleSettings::defaults());
        }

        app()->forgetInstance(AgendaSettings::class);
        app()->forgetInstance(SettingsReader::class);
        app()->forgetInstance(ClinicScheduleSettingsRepository::class);
        app()->forgetInstance(ClinicHoursProvider::class);
    }
}

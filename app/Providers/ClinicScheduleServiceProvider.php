<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Appointments\Contracts\ClinicHoursProvider;
use App\Support\Appointments\SettingsClinicHoursProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Registra la fuente del horario de atención de la clínica.
 *
 * Vive en su propio provider (y no en AppServiceProvider) porque ese archivo
 * pertenece a otro carril. El carril de `booking-slots` puede sobrescribir el
 * binding de `ClinicHoursProvider` con la implementación del plugin.
 */
final class ClinicScheduleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ClinicHoursProvider::class, SettingsClinicHoursProvider::class);
    }
}

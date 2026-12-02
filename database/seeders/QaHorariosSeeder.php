<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Settings\ClinicScheduleSettings;
use App\Settings\ClinicScheduleSettingsRepository;
use Illuminate\Database\Seeder;

/**
 * Horario de atención para demo/QA con tramos distintos por día.
 *
 * NO se registra en DatabaseSeeder: producción usa el valor por defecto de
 * `config/sigcm.php` hasta que un administrador guarde el horario desde la UI.
 *
 *   php artisan db:seed --class=QaHorariosSeeder
 *
 * Deja lun–vie con dos tramos (mañana y tarde), sábado solo por la mañana y
 * domingo cerrado, para poder probar los rechazos de agenda.
 */
class QaHorariosSeeder extends Seeder
{
    public function run(): void
    {
        $week = [
            1 => [
                ['opens_at' => '08:00', 'closes_at' => '12:00'],
                ['opens_at' => '14:00', 'closes_at' => '19:00'],
            ],
            2 => [
                ['opens_at' => '08:00', 'closes_at' => '12:00'],
                ['opens_at' => '14:00', 'closes_at' => '19:00'],
            ],
            3 => [
                ['opens_at' => '08:00', 'closes_at' => '12:00'],
                ['opens_at' => '14:00', 'closes_at' => '19:00'],
            ],
            4 => [
                ['opens_at' => '08:00', 'closes_at' => '12:00'],
                ['opens_at' => '14:00', 'closes_at' => '19:00'],
            ],
            5 => [
                ['opens_at' => '08:00', 'closes_at' => '12:00'],
                ['opens_at' => '14:00', 'closes_at' => '19:00'],
            ],
            6 => [
                ['opens_at' => '08:00', 'closes_at' => '12:00'],
            ],
            7 => [],
        ];

        app(ClinicScheduleSettingsRepository::class)->put(ClinicScheduleSettings::fromArray($week));

        $this->command?->info('Horario de QA aplicado: lun–vie 08:00–12:00 y 14:00–19:00, sábado 08:00–12:00, domingo cerrado.');
    }
}

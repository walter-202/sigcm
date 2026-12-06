<?php

declare(strict_types=1);

namespace Tests\Feature\Pulido;

use App\Settings\ClinicScheduleSettings;
use App\Settings\ClinicScheduleSettingsRepository;
use App\Support\Appointments\AppointmentSchedulePolicy;
use App\Support\Appointments\Contracts\ClinicHoursProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * El rechazo por «fuera de horario» debe listar los tramos reales del día
 * (p. ej. «08:00–12:00 y 14:00–19:00») y no repetir el mismo rango dos veces.
 */
class MensajeFueraDeHorarioTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        $this->travelTo(Carbon::parse('2026-11-30 09:00:00', 'America/La_Paz'));
    }

    protected function tearDown(): void
    {
        $this->resetClinicSchedule();
        $this->travelBack();
        DB::purge('pgsql');

        parent::tearDown();
    }

    public function test_el_mensaje_lista_los_dos_tramos_del_dia_sin_repetir_el_rango(): void
    {
        $this->inRollback(function (): void {
            $this->applyQaWeek();

            $mensaje = $this->mensajeAlAgendar('2026-12-07 13:00:00');

            $this->assertStringContainsString('08:00–12:00 y 14:00–19:00', $mensaje);
            $this->assertStringNotContainsString('08:00–12:00 a 08:00–12:00', $mensaje);
            $this->assertSame(1, substr_count($mensaje, '08:00–12:00'));
            $this->assertSame(1, substr_count($mensaje, '14:00–19:00'));
        });
    }

    public function test_un_dia_con_un_solo_tramo_muestra_solo_ese_tramo(): void
    {
        $this->inRollback(function (): void {
            $this->applyQaWeek();

            // Sábado 05/12/2026 abre solo por la mañana.
            $mensaje = $this->mensajeAlAgendar('2026-12-05 15:00:00');

            $this->assertStringContainsString('08:00–12:00', $mensaje);
            $this->assertStringNotContainsString('14:00–19:00', $mensaje);
            $this->assertSame(1, substr_count($mensaje, '08:00–12:00'));
        });
    }

    public function test_el_mensaje_concuerda_con_las_etiquetas_inicio_y_fin(): void
    {
        $this->inRollback(function (): void {
            $this->applyQaWeek();

            $mensaje = $this->mensajeAlAgendar('2026-12-07 13:00:00');

            $this->assertStringStartsWith('El campo «Inicio» está fuera del horario de atención', $mensaje);
            $this->assertStringNotContainsString('La inicio', $mensaje);
            $this->assertStringNotContainsString('La fin', $mensaje);

            $mensajeFin = $this->mensajeAlValidarFin('2026-12-07 13:30:00');

            $this->assertStringStartsWith('El campo «Fin» está fuera del horario de atención', $mensajeFin);
            $this->assertStringNotContainsString('La fin', $mensajeFin);
        });
    }

    public function test_el_dia_cerrado_concuerda_con_la_etiqueta_del_campo(): void
    {
        $this->inRollback(function (): void {
            $this->applyQaWeek();

            // Domingo 06/12/2026 está cerrado.
            $mensaje = $this->mensajeAlAgendar('2026-12-06 09:00:00');

            $this->assertStringStartsWith('El campo «Inicio» cae fuera del horario de atención', $mensaje);
            $this->assertStringNotContainsString('La inicio', $mensaje);
        });
    }

    private function mensajeAlAgendar(string $inicio): string
    {
        try {
            AppointmentSchedulePolicy::for()->assertStartIsSchedulable($inicio);
        } catch (InvalidArgumentException $exception) {
            return $exception->getMessage();
        }

        $this->fail("Se esperaba el rechazo por horario para {$inicio}.");
    }

    private function mensajeAlValidarFin(string $fin): string
    {
        try {
            AppointmentSchedulePolicy::for()->assertEndIsSchedulable($fin);
        } catch (InvalidArgumentException $exception) {
            return $exception->getMessage();
        }

        $this->fail("Se esperaba el rechazo por horario para el fin {$fin}.");
    }

    private function applyQaWeek(): void
    {
        $week = array_fill(1, 7, []);

        foreach ([1, 2, 3, 4, 5] as $day) {
            $week[$day] = [
                ['opens_at' => '08:00', 'closes_at' => '12:00'],
                ['opens_at' => '14:00', 'closes_at' => '19:00'],
            ];
        }

        $week[6] = [['opens_at' => '08:00', 'closes_at' => '12:00']];

        app(ClinicScheduleSettingsRepository::class)->put(ClinicScheduleSettings::fromArray($week));
        app()->forgetInstance(ClinicHoursProvider::class);
    }

    private function resetClinicSchedule(): void
    {
        if (! $this->app->bound('db')) {
            return;
        }

        DB::table('clinic_settings')
            ->where('key', ClinicScheduleSettingsRepository::SETTING_KEY)
            ->delete();

        app()->forgetInstance(ClinicHoursProvider::class);
        app()->forgetInstance(ClinicScheduleSettingsRepository::class);
    }

    /**
     * @param  callable(): void  $callback
     */
    private function inRollback(callable $callback): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $callback();
        } finally {
            $connection->rollBack();
        }
    }
}

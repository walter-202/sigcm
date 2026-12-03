<?php

declare(strict_types=1);

namespace Tests\Feature\ZonaHoraria;

use App\Actions\Appointments\ReprogramarCita;
use App\Actions\Appointments\ReservarCita;
use App\Data\Appointments\ReprogramarCitaData;
use App\Data\Appointments\ReservarCitaData;
use App\Enums\AppointmentStatus;
use App\Filament\Resources\Appointments\Pages\EditAppointment;
use App\Filament\Resources\MedicalConsultations\Pages\CreateMedicalConsultation;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Site;
use App\Models\User;
use App\Settings\AgendaSettings;
use App\Support\Sites\ClinicTimezone;
use App\Support\Sites\CurrentSite;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * issue #3: la clínica vive en `America/La_Paz` y toda la app debe hablar ese
 * reloj, con PostgreSQL guardando `timestamptz` (el instante no cambia).
 *
 * Fechas fijas con `travelTo`, nunca relativas al seed.
 */
class ZonaHorariaTest extends TestCase
{
    private User $recepcion;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');

        $this->recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();

        app(CurrentSite::class)->set(
            (int) Site::query()->orderBy('id')->value('id')
        );
    }

    protected function tearDown(): void
    {
        app(CurrentSite::class)->set(null);
        Carbon::setTestNow();
        DB::purge('pgsql');

        parent::tearDown();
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

    private function citaDeLasNueve(): Appointment
    {
        return Appointment::factory()->create([
            'patient_id' => Patient::factory(),
            'doctor_id' => Doctor::factory(),
            // 09:00 en La Paz = 13:00 UTC.
            'starts_at' => '2026-12-22 09:00:00-04',
            'ends_at' => '2026-12-22 09:30:00-04',
            'status' => AppointmentStatus::Confirmed,
        ]);
    }

    public function test_el_punto_unico_de_zona_devuelve_la_paz_hoy(): void
    {
        $timezone = app(ClinicTimezone::class);

        $central = Site::query()->orderBy('id')->firstOrFail();

        expect($timezone->app())->toBe('America/La_Paz')
            ->and($timezone->forSite($central))->toBe('America/La_Paz')
            ->and($timezone->forSite(null))->toBe('America/La_Paz')
            // Una sede sin zona válida cae a la de la app, no rompe.
            ->and($timezone->forSite(new Site(['timezone' => 'No/Existe'])))->toBe('America/La_Paz');
    }

    public function test_la_zona_de_la_sede_actual_manda_en_el_punto_unico(): void
    {
        $this->inRollback(function (): void {
            // Simula una sede futura en otra zona: el punto único debe respetarla
            // aunque hoy todas sean de Bolivia.
            $otra = Site::query()->create([
                'name' => 'Sede Experimental',
                'code' => 'EXP',
                'timezone' => 'America/Bogota',
                'is_active' => true,
            ]);

            app(CurrentSite::class)->set($otra->id);

            expect(app(ClinicTimezone::class)->forCurrentSite())->toBe('America/Bogota');
        });
    }

    public function test_la_app_y_la_sesion_de_postgresql_usan_la_paz(): void
    {
        expect(config('app.timezone'))->toBe('America/La_Paz')
            ->and(date_default_timezone_get())->toBe('America/La_Paz')
            ->and(config('database.connections.pgsql.timezone'))->toBe('America/La_Paz')
            ->and(DB::connection('pgsql')->selectOne('SHOW TIME ZONE')->TimeZone)->toBe('America/La_Paz');
    }

    public function test_editar_una_cita_sin_cambios_no_mueve_la_hora(): void
    {
        $this->inRollback(function (): void {
            $this->travelTo(Carbon::parse('2026-12-20 10:00:00', 'America/La_Paz'));

            $appointment = $this->citaDeLasNueve();
            $epochAntes = $appointment->fresh()?->startMoment()->getTimestamp();
            $this->assertSame(Carbon::parse('2026-12-22 13:00:00', 'UTC')->getTimestamp(), $epochAntes);

            $this->actingAs($this->recepcion);

            // Guardar varias veces no debe acumular desplazamiento.
            foreach (range(1, 3) as $intento) {
                Livewire::test(EditAppointment::class, [
                    'record' => $appointment->getRouteKey(),
                ])->call('save')->assertHasNoFormErrors();
            }

            $appointment->refresh();
            $this->assertSame($epochAntes, $appointment->startMoment()->getTimestamp());
            $this->assertSame('09:00', $appointment->startMoment()->format('H:i'));
        });
    }

    public function test_crear_a_las_nueve_locales_queda_nueve_en_la_base(): void
    {
        $this->inRollback(function (): void {
            $this->travelTo(Carbon::parse('2026-12-20 10:00:00', 'America/La_Paz'));
            $this->actingAs($this->recepcion);

            $cita = app(ReservarCita::class)->handle(new ReservarCitaData(
                patientId: Patient::factory()->create()->id,
                doctorId: Doctor::factory()->create()->id,
                startsAt: '2026-12-22 09:00:00',
                endsAt: '2026-12-22 09:30:00',
                createdByUserId: $this->recepcion->id,
            ));

            // En la app, 09:00 en La Paz.
            expect($cita->startMoment()->format('H:i'))->toBe('09:00')
                // En la base, el instante es 13:00 UTC (timestamptz).
                ->and($cita->startMoment()->utc()->format('H:i'))->toBe('13:00');

            $enBase = DB::connection('pgsql')->selectOne(
                "SELECT to_char(starts_at AT TIME ZONE 'America/La_Paz', 'HH24:MI') AS local,
                        to_char(starts_at AT TIME ZONE 'UTC', 'HH24:MI') AS utc
                 FROM appointments WHERE id = ?",
                [$cita->getKey()],
            );

            expect($enBase->local)->toBe('09:00')
                ->and($enBase->utc)->toBe('13:00');
        });
    }

    public function test_una_consulta_creada_ahora_no_nace_en_el_futuro(): void
    {
        $this->inRollback(function (): void {
            // 22:30 en La Paz ya es el día siguiente en UTC: el caso que rompía.
            $this->travelTo(Carbon::parse('2026-12-22 22:30:00', 'America/La_Paz'));

            $medico = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
            $this->actingAs($medico);

            $component = Livewire::test(
                CreateMedicalConsultation::class
            );

            $occurredAt = Carbon::parse($component->get('data.occurred_at'), config('app.timezone'));

            expect($occurredAt->format('Y-m-d H:i'))->toBe('2026-12-22 22:30')
                ->and($occurredAt->lessThanOrEqualTo(now()))->toBeTrue();
        });
    }

    public function test_el_arrastre_del_calendario_conserva_la_hora_local(): void
    {
        $this->inRollback(function (): void {
            $this->travelTo(Carbon::parse('2026-12-20 10:00:00', 'America/La_Paz'));

            $cita = $this->citaDeLasNueve();

            app(ReprogramarCita::class)->handle(
                appointment: $cita,
                actorUserId: $this->recepcion->id,
                // El navegador envía el instante con su offset (La Paz = -04).
                data: new ReprogramarCitaData(
                    newStart: '2026-12-22T15:00:00-04:00',
                    newEnd: '2026-12-22T15:30:00-04:00',
                    reason: 'Arrastre en la agenda',
                ),
            );

            expect($cita->fresh()?->startMoment()->format('H:i'))->toBe('15:00');
        });
    }

    public function test_vencida_respeta_la_tolerancia_en_hora_local(): void
    {
        $this->inRollback(function (): void {
            $settings = app(AgendaSettings::class);
            $settings->expiry_grace_minutes = 60;
            $settings->save();

            $cita = $this->citaDeLasNueve();

            // 10:15 local: dentro de los 60 min posteriores al fin (09:30).
            $this->travelTo(Carbon::parse('2026-12-22 10:15:00', 'America/La_Paz'));
            expect($cita->fresh()?->isPastTolerance())->toBeFalse();

            // 10:45 local: fuera de tolerancia.
            $this->travelTo(Carbon::parse('2026-12-22 10:45:00', 'America/La_Paz'));
            expect($cita->fresh()?->isPastTolerance())->toBeTrue();

            $settings->expiry_grace_minutes = 60;
            $settings->save();
        });
    }

    public function test_el_comando_de_vencidas_usa_la_hora_local(): void
    {
        $this->inRollback(function (): void {
            $cita = $this->citaDeLasNueve();

            // Justo después del fin + 60 min: ya venció (11:00 local = 15:00 UTC).
            $this->travelTo(Carbon::parse('2026-12-22 11:00:00', 'America/La_Paz'));

            $this->artisan('sigcm:cerrar-citas-vencidas')->assertSuccessful();

            expect($cita->fresh()?->currentStatus())->toBe(AppointmentStatus::Expired);
        });
    }
}

<?php

namespace Tests\Feature\Timezone;

use App\Enums\AppointmentStatus;
use App\Filament\Resources\Appointments\Pages\EditAppointment;
use App\Filament\Resources\MedicalConsultations\Pages\CreateMedicalConsultation;
use App\Filament\Widgets\AgendaCalendarWidget;
use App\Models\Appointment;
use App\Models\User;
use Carbon\Carbon;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TimezoneLaPazTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        putenv('PGOPTIONS');
        DB::purge('pgsql');

        parent::tearDown();
    }

    public function test_timezone_de_la_app_es_america_la_paz(): void
    {
        $this->assertSame('America/La_Paz', config('app.timezone'));
        $this->assertSame('America/La_Paz', date_default_timezone_get());
        $this->assertSame('America/La_Paz', FilamentTimezone::get());
        $this->assertSame('America/La_Paz', config('database.connections.pgsql.timezone'));
        $this->assertSame('America/La_Paz', config('database.connections.pgsql_asistente.timezone'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function serverTimezones(): array
    {
        return [
            'servidor PostgreSQL en America/La_Paz (local)' => ['America/La_Paz'],
            'servidor PostgreSQL en UTC (Render)' => ['UTC'],
        ];
    }

    /**
     * Simula el valor por defecto del servidor PostgreSQL (libpq lee PGOPTIONS al conectar).
     * Después de `config('database.connections.pgsql.timezone')` la sesión debe quedar en La Paz.
     */
    private function conectarConServidorEn(string $serverTimezone): void
    {
        putenv("PGOPTIONS=-c timezone={$serverTimezone}");
        DB::purge('pgsql');
    }

    #[DataProvider('serverTimezones')]
    public function test_la_sesion_de_postgresql_se_fija_en_la_zona_configurada(string $serverTimezone): void
    {
        $this->conectarConServidorEn($serverTimezone);

        $this->assertSame('America/La_Paz', DB::connection('pgsql')->selectOne('SHOW TIME ZONE')->TimeZone);

        // Sin la clave `timezone` la sesión heredaría la del servidor: por eso se fija en la conexión.
        config(['database.connections.pgsql.timezone' => null]);
        DB::purge('pgsql');
        $this->assertSame($serverTimezone, DB::connection('pgsql')->selectOne('SHOW TIME ZONE')->TimeZone);
    }

    #[DataProvider('serverTimezones')]
    public function test_editar_cita_no_desplaza_la_hora(string $serverTimezone): void
    {
        $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
        $this->conectarConServidorEn($serverTimezone);
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $this->actingAs($recepcion);

            $appointment = Appointment::factory()->create([
                'doctor_id' => 1,
                'patient_id' => 1,
                'starts_at' => '2026-12-22 09:00:00-04',
                'ends_at' => '2026-12-22 09:30:00-04',
                'status' => AppointmentStatus::Confirmed,
                'reason' => 'Prueba de zona horaria',
            ]);

            $startsBefore = $appointment->fresh()->starts_at->getTimestamp();
            $endsBefore = $appointment->fresh()->ends_at->getTimestamp();
            $this->assertSame(Carbon::parse('2026-12-22 13:00:00', 'UTC')->getTimestamp(), $startsBefore);

            // El formulario muestra la hora de La Paz, no la de UTC.
            $component = Livewire::test(EditAppointment::class, ['record' => $appointment->getKey()])
                ->assertSchemaStateSet(['starts_at' => '2026-12-22 09:00', 'ends_at' => '2026-12-22 09:30']);

            // Guardar sin cambios no mueve la cita (antes sumaba +4 h en cada guardado).
            $component->call('save')->assertHasNoFormErrors();
            $component->call('save')->assertHasNoFormErrors();

            $appointment = $appointment->fresh();
            $this->assertSame($startsBefore, $appointment->starts_at->getTimestamp());
            $this->assertSame($endsBefore, $appointment->ends_at->getTimestamp());
            $this->assertSame('09:00', $appointment->starts_at->format('H:i'));
            $this->assertSame(
                '2026-12-22 09:00:00-04',
                $connection->selectOne("SELECT to_char(starts_at AT TIME ZONE 'America/La_Paz', 'YYYY-MM-DD HH24:MI:SS') || '-04' AS v FROM appointments WHERE id = ?", [$appointment->id])->v
            );
        } finally {
            $connection->rollBack();
            DB::purge('pgsql');
        }
    }

    public function test_consulta_por_defecto_usa_hora_local_y_no_acepta_futuro(): void
    {
        $medico = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();

        // 22:30 en La Paz = 02:30 UTC del día siguiente: "hoy" debe seguir siendo el día local.
        Carbon::setTestNow(Carbon::parse('2026-12-23 02:30:00', 'UTC'));
        $this->actingAs($medico);

        $component = Livewire::test(CreateMedicalConsultation::class);
        $occurredAt = Carbon::parse($component->get('data.occurred_at'), config('app.timezone'));

        $this->assertSame('2026-12-22 22:30', $occurredAt->format('Y-m-d H:i'));

        $component
            ->set('data.occurred_at', now()->addDay()->format('Y-m-d H:i:s'))
            ->call('create')
            ->assertHasFormErrors(['occurred_at']);
    }

    public function test_agenda_muestra_la_misma_hora_que_el_formulario_sin_importar_el_navegador(): void
    {
        $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $this->actingAs($recepcion);

            Appointment::factory()->create([
                'doctor_id' => 1,
                'patient_id' => 1,
                'starts_at' => '2026-12-22 09:00:00-04',
                'ends_at' => '2026-12-22 09:30:00-04',
                'status' => AppointmentStatus::Confirmed,
                'reason' => 'Agenda zona horaria',
            ]);

            $widget = Livewire::test(AgendaCalendarWidget::class)->instance();

            // Mismo resultado con navegador en Bolivia (240) o en otra zona (0): la hora es la de La Paz.
            foreach ([240, 0, -60] as $browserOffset) {
                $events = collect($widget->getEventsJs([
                    'startStr' => '2026-12-21T00:00:00-04:00',
                    'endStr' => '2026-12-27T23:59:59-04:00',
                    'tzOffset' => $browserOffset,
                ]));

                $event = $events->first(fn (array $e): bool => str_contains($e['start'], '2026-12-22'));
                $this->assertNotNull($event, "sin evento con tzOffset {$browserOffset}");
                $this->assertSame('2026-12-22T09:00:00-04:00', $event['start']);
                $this->assertSame('2026-12-22T09:30:00-04:00', $event['end']);
            }
        } finally {
            $connection->rollBack();
        }
    }
}

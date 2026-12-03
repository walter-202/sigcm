<?php

namespace Tests\Feature\Agenda;

use App\Enums\AppointmentStatus;
use App\Filament\Pages\HorarioAtencion;
use App\Filament\Resources\Appointments\Pages\CreateAppointment;
use App\Models\Appointment;
use App\Models\Site;
use App\Models\User;
use App\Settings\ClinicScheduleSettings;
use App\Settings\ClinicScheduleSettingsRepository;
use App\Support\Appointments\AppointmentSchedulePolicy;
use App\Support\Appointments\Contracts\ClinicHoursProvider;
use App\Support\Appointments\SettingsClinicHoursProvider;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Agenda\Concerns\CleansClinicSchedule;
use Tests\TestCase;

/**
 * Horario de atención configurable desde la UI y su efecto en la validación de
 * agenda (#7). Usa el horario de `QaHorariosSeeder`: lun–vie con dos tramos,
 * sábado solo por la mañana y domingo cerrado.
 */
class HorarioAtencionTest extends TestCase
{
    use CleansClinicSchedule;

    private User $admin;

    /**
     * @var array<int, list<array{opens_at: string, closes_at: string}>>
     */
    private array $qaWeek = [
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

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');

        $this->resetClinicSchedule();

        // Miércoles 02/12/2026 a las 08:00 en La Paz.
        Carbon::setTestNow(Carbon::parse('2026-12-02 08:00:00', 'America/La_Paz'));

        $this->admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
    }

    protected function tearDown(): void
    {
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

    private function applyQaWeek(): void
    {
        app(ClinicScheduleSettingsRepository::class)->put(
            ClinicScheduleSettings::fromArray($this->qaWeek)
        );

        app()->forgetInstance(ClinicHoursProvider::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function fill(array $overrides = []): array
    {
        return [
            'patient_id' => 2,
            'doctor_id' => 2,
            // `super_admin` en «Todas» debe elegir la sede al crear la cita.
            'site_id' => Site::query()->orderBy('id')->value('id'),
            'starts_at' => '2026-12-04 08:00:00',
            'ends_at' => '2026-12-04 08:30:00',
            'status' => AppointmentStatus::Pending->value,
            ...$overrides,
        ];
    }

    public function test_el_horario_por_defecto_viene_del_config_sin_configuracion_guardada(): void
    {
        $this->inRollback(function (): void {
            $this->resetClinicSchedule();

            $settings = app(ClinicScheduleSettingsRepository::class)->get();

            $this->assertSame('07:00', $settings->forDay(1)[0]['opens_at']);
            $this->assertSame('20:00', $settings->forDay(1)[0]['closes_at']);
            $this->assertSame([], $settings->forDay(7));
        });
    }

    public function test_se_puede_guardar_el_horario_semanal_desde_los_ajustes(): void
    {
        $this->inRollback(function (): void {
            // Se parte del horario de QA para que el repeater ya tenga dos tramos
            // en los días laborables, igual que en la pantalla real.
            $this->applyQaWeek();
            $this->actingAs($this->admin);

            $component = Livewire::test(HorarioAtencion::class);
            $component->assertOk();

            $week = $component->get('data.week');

            $tuesdayKey = collect($week)->search(fn (array $row): bool => (int) $row['day'] === 2);
            $saturdayKey = collect($week)->search(fn (array $row): bool => (int) $row['day'] === 6);

            $this->assertIsString($tuesdayKey);
            $this->assertIsString($saturdayKey);

            // Los tramos también se indexan por UUID: se toma el segundo del martes.
            $secondOpeningKey = array_keys($week[$tuesdayKey]['openings'])[1];

            $component
                ->set("data.week.{$tuesdayKey}.openings.{$secondOpeningKey}.opens_at", '15:00')
                ->set("data.week.{$saturdayKey}.is_open", false)
                ->call('save')
                ->assertHasNoErrors();

            app()->forgetInstance(ClinicHoursProvider::class);

            $settings = app(ClinicScheduleSettingsRepository::class)->get();

            $this->assertSame(2, count($settings->forDay(2)));
            $this->assertSame('15:00', $settings->forDay(2)[1]['opens_at']);
            $this->assertSame([], $settings->forDay(6));
        });
    }

    public function test_un_cambio_de_horario_desde_ajustes_se_aplica_a_la_agenda(): void
    {
        $this->inRollback(function (): void {
            $this->applyQaWeek();
            $this->actingAs($this->admin);

            // Viernes 04/12/2026 a las 10:00: con el horario de QA cae en el tramo
            // de la mañana, así que debería aceptarse.
            Livewire::test(CreateAppointment::class)
                ->fillForm($this->fill(['starts_at' => '2026-12-04 10:00:00', 'ends_at' => '2026-12-04 10:30:00']))
                ->call('create')
                ->assertHasNoFormErrors();

            $this->assertSame(1, Appointment::query()->where('starts_at', '2026-12-04 14:00:00+00')->count());

            // Ahora el administrador cierra los viernes y la misma franja se rechaza.
            $week = $this->qaWeek;
            $week[5] = [];

            app(ClinicScheduleSettingsRepository::class)->put(ClinicScheduleSettings::fromArray($week));
            app()->forgetInstance(ClinicHoursProvider::class);

            Livewire::test(CreateAppointment::class)
                ->fillForm($this->fill([
                    'patient_id' => 3,
                    'doctor_id' => 3,
                    'starts_at' => '2026-12-04 10:00:00',
                    'ends_at' => '2026-12-04 10:30:00',
                ]))
                ->call('create')
                ->assertHasFormErrors(['starts_at']);
        });
    }

    public function test_rechaza_una_hora_entre_tramos_del_mismo_dia(): void
    {
        $this->inRollback(function (): void {
            $this->applyQaWeek();
            $this->actingAs($this->admin);
            $this->actingAs(User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail());

            // Viernes a las 13:00: entre el tramo 08–12 y el 14–19.
            Livewire::test(CreateAppointment::class)
                ->fillForm($this->fill(['starts_at' => '2026-12-04 13:00:00', 'ends_at' => '2026-12-04 13:30:00']))
                ->call('create')
                ->assertHasFormErrors(['starts_at']);

            $this->assertSame(0, Appointment::query()->where('starts_at', '2026-12-04 17:00:00+00')->count());
        });
    }

    public function test_acepta_el_tramo_de_la_tarde(): void
    {
        $this->inRollback(function (): void {
            $this->applyQaWeek();
            $this->actingAs(User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail());

            Livewire::test(CreateAppointment::class)
                ->fillForm($this->fill([
                    'patient_id' => 6,
                    'doctor_id' => 6,
                    'starts_at' => '2026-12-04 15:00:00',
                    'ends_at' => '2026-12-04 15:30:00',
                ]))
                ->call('create')
                ->assertHasNoFormErrors();

            $this->assertSame(1, Appointment::query()
                ->where('patient_id', 6)
                ->where('doctor_id', 6)
                ->where('starts_at', '2026-12-04 19:00:00+00')
                ->count());
        });
    }

    public function test_sabado_por_la_tarde_esta_cerrado(): void
    {
        $this->inRollback(function (): void {
            $this->applyQaWeek();
            $this->actingAs(User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail());

            // Sábado 05/12/2026 15:00: el sábado solo abre 08:00–12:00.
            Livewire::test(CreateAppointment::class)
                ->fillForm($this->fill(['starts_at' => '2026-12-05 15:00:00', 'ends_at' => '2026-12-05 15:30:00']))
                ->call('create')
                ->assertHasFormErrors(['starts_at']);
        });
    }

    public function test_sabado_por_la_manana_se_acepta(): void
    {
        $this->inRollback(function (): void {
            $this->applyQaWeek();
            $this->actingAs(User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail());

            Livewire::test(CreateAppointment::class)
                ->fillForm($this->fill(['starts_at' => '2026-12-05 09:00:00', 'ends_at' => '2026-12-05 09:30:00']))
                ->call('create')
                ->assertHasNoFormErrors();
        });
    }

    public function test_domingo_esta_cerrado(): void
    {
        $this->inRollback(function (): void {
            $this->applyQaWeek();
            $this->actingAs(User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail());

            Livewire::test(CreateAppointment::class)
                ->fillForm($this->fill(['starts_at' => '2026-12-06 09:00:00', 'ends_at' => '2026-12-06 09:30:00']))
                ->call('create')
                ->assertHasFormErrors(['starts_at']);
        });
    }

    public function test_el_proveedor_por_defecto_es_el_de_ajustes(): void
    {
        $provider = app(ClinicHoursProvider::class);

        $this->assertInstanceOf(SettingsClinicHoursProvider::class, $provider);
        $this->assertInstanceOf(ClinicHoursProvider::class, AppointmentSchedulePolicy::for()->clinicHours());
    }

    public function test_la_pagina_de_ajustes_renderiza_solo_para_admin(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->admin);

            $this->get('/admin/horario-atencion')
                ->assertOk()
                ->assertSee(__('sigcm.clinic_settings.title'));

            $component = Livewire::test(HorarioAtencion::class);
            $component->assertOk();
            $this->assertCount(7, $component->get('data.week'));

            $medico = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
            $this->actingAs($medico);
            $this->assertFalse(HorarioAtencion::canAccess());
        });
    }

    public function test_la_tolerancia_por_defecto_es_de_sesenta_minutos(): void
    {
        // Valor que Walter fijó para SIGCM: 60 minutos después de `ends_at`.
        $this->assertSame(60, (int) config('sigcm.appointments.expiry_grace_minutes'));

        $appointment = Appointment::factory()->make([
            'starts_at' => '2026-12-02 09:00:00-04',
            'ends_at' => '2026-12-02 09:30:00-04',
            'status' => AppointmentStatus::Confirmed,
        ]);

        // 10:15 es antes de 09:30 + 60 min: todavía dentro de tolerancia.
        $this->assertFalse($appointment->isPastTolerance(Carbon::parse('2026-12-02 10:15:00', 'America/La_Paz')));

        // 10:45 supera la tolerancia.
        $this->assertTrue($appointment->isPastTolerance(Carbon::parse('2026-12-02 10:45:00', 'America/La_Paz')));
    }
}

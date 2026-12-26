<?php

declare(strict_types=1);

namespace Tests\Feature\Sedes;

use App\Actions\Appointments\ReservarCita;
use App\Data\Appointments\ReservarCitaData;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Resources\Appointments\Pages\CreateAppointment;
use App\Models\Appointment;
use App\Models\Charge;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Scopes\SiteScope;
use App\Models\Site;
use App\Models\User;
use App\Support\Sites\ClinicTimezone;
use App\Support\Sites\CurrentSite;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoMultisedeSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Multisede (#36): aislamiento entre sedes, sede actual en sesión y permisos.
 *
 * Es una sola empresa con varias sedes: pacientes e historia clínica son
 * compartidos, pero la agenda se segmenta por sede.
 */
class MultisedeTest extends TestCase
{
    private Site $central;

    private Site $norte;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(DemoMultisedeSeeder::class);

        $this->central = Site::query()->where('code', 'CENTRAL')->firstOrFail();
        $this->norte = Site::query()->where('code', 'NORTE')->firstOrFail();

        app(CurrentSite::class)->set(null);
    }

    protected function tearDown(): void
    {
        app(CurrentSite::class)->set(null);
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
            app(CurrentSite::class)->set(null);
        }
    }

    private function user(string $email): User
    {
        return User::query()->where('email', $email)->firstOrFail();
    }

    private function appointmentAt(Site $site, ?Doctor $doctor = null, ?Patient $patient = null): Appointment
    {
        $doctor ??= $site->doctors()->firstOrFail();
        $patient ??= Patient::factory()->create();

        return Appointment::withoutGlobalScope(SiteScope::class)->create([
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'site_id' => $site->id,
            'starts_at' => '2026-12-10 09:00:00-04',
            'ends_at' => '2026-12-10 09:30:00-04',
            'status' => 'confirmed',
            'reason' => "Cita de {$site->name}",
        ]);
    }

    public function test_la_migracion_dejo_la_sede_inicial_y_rellena_las_citas(): void
    {
        // Toda la operación previa quedó en la sede inicial, y site_id es obligatorio.
        $sinSede = DB::table('appointments')->whereNull('site_id')->count();

        expect($this->central->name)->toBe('Sede Central')
            ->and($sinSede)->toBe(0);
    }

    public function test_la_recepcion_de_norte_solo_ve_citas_de_su_sede(): void
    {
        $this->inRollback(function (): void {
            $this->appointmentAt($this->central);
            $this->appointmentAt($this->norte);

            $recepcionNorte = $this->user('recepcion.norte@sigcm.local');
            $this->actingAs($recepcionNorte);

            $visibles = Appointment::query()->pluck('site_id')->unique()->all();

            expect($visibles)->toBe([$this->norte->id]);
        });
    }

    public function test_la_recepcion_de_norte_recibe_403_en_una_cita_de_central(): void
    {
        $this->inRollback(function (): void {
            $citaCentral = $this->appointmentAt($this->central);
            $recepcionNorte = $this->user('recepcion.norte@sigcm.local');

            $this->actingAs($recepcionNorte);

            $this->get("/admin/appointments/{$citaCentral->id}")->assertForbidden();
        });
    }

    public function test_la_recepcion_de_norte_abre_su_propia_cita(): void
    {
        $this->inRollback(function (): void {
            $citaNorte = $this->appointmentAt($this->norte);
            $recepcionNorte = $this->user('recepcion.norte@sigcm.local');

            $this->actingAs($recepcionNorte);

            $this->get("/admin/appointments/{$citaNorte->id}")->assertOk();
        });
    }

    public function test_super_admin_ve_las_citas_de_todas_las_sedes(): void
    {
        $this->inRollback(function (): void {
            $this->appointmentAt($this->central);
            $this->appointmentAt($this->norte);

            $admin = $this->user('admin@sigcm.local');
            $this->actingAs($admin);
            app(CurrentSite::class)->set(null);

            $sedes = Appointment::query()->pluck('site_id')->unique()->sort()->values()->all();

            expect($sedes)->toBe([$this->central->id, $this->norte->id]);
        });
    }

    public function test_super_admin_puede_acotar_a_una_sede(): void
    {
        $this->inRollback(function (): void {
            $this->appointmentAt($this->central);
            $this->appointmentAt($this->norte);

            $admin = $this->user('admin@sigcm.local');
            $this->actingAs($admin);
            app(CurrentSite::class)->set($this->norte->id);

            $sedes = Appointment::query()->pluck('site_id')->unique()->all();

            expect($sedes)->toBe([$this->norte->id]);
        });
    }

    public function test_la_sede_actual_se_guarda_en_sesion(): void
    {
        $this->inRollback(function (): void {
            $current = app(CurrentSite::class);

            expect($current->id())->toBeNull()
                ->and($current->isAll())->toBeTrue();

            $current->set($this->norte->id);

            expect($current->id())->toBe($this->norte->id)
                ->and($current->isAll())->toBeFalse()
                ->and($current->site()?->code)->toBe('NORTE');

            $current->set(null);

            expect($current->id())->toBeNull()
                ->and($current->isAll())->toBeTrue();
        });
    }

    public function test_un_usuario_solo_puede_elegir_sus_sedes_asignadas(): void
    {
        $this->inRollback(function (): void {
            $current = app(CurrentSite::class);
            $recepcionNorte = $this->user('recepcion.norte@sigcm.local');
            $admin = $this->user('admin@sigcm.local');

            expect($current->availableFor($recepcionNorte)->pluck('code')->all())->toBe(['NORTE'])
                ->and($current->availableFor($admin)->pluck('code')->all())->toContain('CENTRAL', 'NORTE');
        });
    }

    public function test_reservar_en_otra_sede_sin_el_medico_asignado_se_rechaza(): void
    {
        $this->inRollback(function (): void {
            $doctorNorte = $this->norte->doctors()->firstOrFail();
            $patient = Patient::factory()->create();
            $recepcionNorte = $this->user('recepcion.norte@sigcm.local');
            $this->actingAs($recepcionNorte);
            app(CurrentSite::class)->set($this->central->id);

            expect(fn () => app(ReservarCita::class)->handle(
                new ReservarCitaData(
                    patientId: $patient->id,
                    doctorId: $doctorNorte->id,
                    startsAt: $this->nextBusinessDay()->setTime(10, 0)->format('Y-m-d H:i:s'),
                    endsAt: $this->nextBusinessDay()->setTime(10, 30)->format('Y-m-d H:i:s'),
                    createdByUserId: $recepcionNorte->id,
                ),
            ))->toThrow(\InvalidArgumentException::class, __('sedes.errors.doctor_not_in_site'));
        });
    }

    public function test_alta_filament_revalida_asignacion_del_medico_al_guardar_sin_crear_cita_ni_cobro(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->user('recepcion.norte@sigcm.local'));
            app(CurrentSite::class)->set($this->norte->id);
            Filament::setCurrentPanel('admin');
            $doctor = Doctor::factory()->create(['is_active' => true]);
            $doctor->sites()->sync([$this->norte->id]);
            $patient = Patient::factory()->create(['is_active' => true]);
            $slot = $this->nextBusinessDay()->setTime(10, 0);
            $page = Livewire::test(CreateAppointment::class)->assertOk()
                ->fillForm([
                    'patient_id' => $patient->id,
                    'doctor_id' => $doctor->id,
                    'starts_at' => $slot->format('Y-m-d H:i'),
                    'ends_at' => $slot->addMinutes(30)->format('Y-m-d H:i'),
                    'status' => 'pending',
                    'reason' => 'Prueba de asignación de sede',
                ]);

            $doctor->sites()->sync([$this->central->id]);
            $charges = Charge::query()->count();
            $page->call('create')->assertHasFormErrors(['doctor_id']);
            $this->assertFalse(Appointment::withoutGlobalScope(SiteScope::class)->where('patient_id', $patient->id)->exists());
            $this->assertSame($charges, Charge::query()->count());
        });
    }

    public function test_reservar_toma_la_sede_actual_y_guarda_site_id(): void
    {
        $this->inRollback(function (): void {
            $doctorNorte = $this->norte->doctors()->firstOrFail();
            $patient = Patient::factory()->create();
            $this->actingAs($this->user('recepcion.norte@sigcm.local'));
            app(CurrentSite::class)->set($this->norte->id);

            $cita = app(ReservarCita::class)->handle(
                new ReservarCitaData(
                    patientId: $patient->id,
                    doctorId: $doctorNorte->id,
                    startsAt: $this->nextBusinessDay()->setTime(11, 0)->format('Y-m-d H:i:s'),
                    endsAt: $this->nextBusinessDay()->setTime(11, 30)->format('Y-m-d H:i:s'),
                ),
            );

            expect($cita->siteIdentifier())->toBe($this->norte->id);
        });
    }

    public function test_reservar_sin_sede_actual_pide_elegir_una(): void
    {
        $this->inRollback(function (): void {
            $doctor = $this->norte->doctors()->firstOrFail();
            $patient = Patient::factory()->create();
            $this->actingAs($this->user('admin@sigcm.local'));
            app(CurrentSite::class)->set(null);

            expect(fn () => app(ReservarCita::class)->handle(
                new ReservarCitaData(
                    patientId: $patient->id,
                    doctorId: $doctor->id,
                    startsAt: $this->nextBusinessDay()->setTime(9, 0)->format('Y-m-d H:i:s'),
                    endsAt: $this->nextBusinessDay()->setTime(9, 30)->format('Y-m-d H:i:s'),
                ),
            ))->toThrow(\InvalidArgumentException::class, __('sedes.errors.site_required'));
        });
    }

    public function test_el_listado_de_citas_no_filtra_citas_de_otra_sede(): void
    {
        $this->inRollback(function (): void {
            $citaCentral = $this->appointmentAt($this->central);
            $citaNorte = $this->appointmentAt($this->norte);

            $recepcionNorte = $this->user('recepcion.norte@sigcm.local');
            $this->actingAs($recepcionNorte);

            $this->get('/admin/appointments')->assertOk();

            $ids = AppointmentResource::getEloquentQuery()
                ->pluck('id')
                ->all();

            expect($ids)->toContain($citaNorte->id)
                ->and($ids)->not->toContain($citaCentral->id);
        });
    }

    public function test_el_recurso_de_sedes_es_solo_para_super_admin(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->user('admin@sigcm.local'));
            $this->get('/admin/sites')->assertOk();

            $this->flushSession();
            $this->actingAs($this->user('recepcion.norte@sigcm.local'));
            $this->get('/admin/sites')->assertForbidden();
        });
    }

    private function nextBusinessDay(): CarbonImmutable
    {
        $day = app(ClinicTimezone::class)->now()->addDays(2)->startOfDay();

        while ($day->isSunday()) {
            $day = $day->addDay();
        }

        return $day;
    }
}

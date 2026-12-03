<?php

declare(strict_types=1);

namespace Tests\Feature\Sedes;

use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Scopes\SiteScope;
use App\Models\Site;
use App\Models\User;
use App\Services\SigcmDatabaseService;
use App\Support\Sites\CurrentSite;
use App\Support\Sites\SiteDashboardScope;
use Database\Seeders\DemoMultisedeSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Los KPI del escritorio respetan la sede actual (#36).
 *
 * Antes, el resumen usaba SQL crudo sin `site_id`, así que la recepción de Sede
 * Norte veía las mismas cifras que la de Sede Central.
 */
class EscritorioPorSedeTest extends TestCase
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

    private function citaEn(Site $site, string $status): Appointment
    {
        // Cada cita usa un médico propio: el EXCLUDE de solape es por médico (no
        // por sede), porque un médico no puede estar en dos sedes a la vez.
        $doctor = Doctor::factory()->create();
        $doctor->sites()->sync([$site->id]);

        return Appointment::withoutGlobalScope(SiteScope::class)->create([
            'patient_id' => Patient::factory()->create()->id,
            'doctor_id' => $doctor->id,
            'site_id' => $site->id,
            'starts_at' => '2026-12-15 09:00:00-04',
            'ends_at' => '2026-12-15 10:00:00-04',
            'status' => $status,
            'reason' => "Cita del escritorio de {$site->name}",
        ]);
    }

    public function test_el_resumen_cuenta_solo_las_citas_de_la_sede_actual(): void
    {
        $this->inRollback(function (): void {
            $service = app(SigcmDatabaseService::class);

            // Recepción de Norte: solo su cita.
            $this->actingAs($this->user('recepcion.norte@sigcm.local'));
            app(CurrentSite::class)->set($this->norte->id);
            $norteAntes = $service->valorizarActividadClinicaCursor();

            $this->flushSession();
            $this->actingAs($this->user('recepcion@sigcm.local'));
            app(CurrentSite::class)->set($this->central->id);
            $centralAntes = $service->valorizarActividadClinicaCursor();

            $this->citaEn($this->norte, 'confirmed');
            $this->citaEn($this->central, 'confirmed');
            $this->citaEn($this->central, 'pending');

            app()->forgetInstance(SiteDashboardScope::class);

            $this->flushSession();
            $this->actingAs($this->user('recepcion.norte@sigcm.local'));
            app(CurrentSite::class)->set($this->norte->id);
            $norteDespues = $service->valorizarActividadClinicaCursor();

            $this->flushSession();
            $this->actingAs($this->user('recepcion@sigcm.local'));
            app(CurrentSite::class)->set($this->central->id);
            $centralDespues = $service->valorizarActividadClinicaCursor();

            // Norte suma 1; Central suma 2. Sin filtro ambos sumarían 3.
            expect($norteDespues['citas_activas'] - $norteAntes['citas_activas'])->toBe(1)
                ->and($centralDespues['citas_activas'] - $centralAntes['citas_activas'])->toBe(2);
        });
    }

    public function test_las_horas_de_agenda_se_calculan_por_sede(): void
    {
        $this->inRollback(function (): void {
            $service = app(SigcmDatabaseService::class);

            $this->actingAs($this->user('recepcion.norte@sigcm.local'));
            app(CurrentSite::class)->set($this->norte->id);
            $norteAntes = (float) $service->valorizarActividadClinicaCursor()['horas_agenda'];

            $this->flushSession();
            $this->actingAs($this->user('recepcion@sigcm.local'));
            app(CurrentSite::class)->set($this->central->id);
            $centralAntes = (float) $service->valorizarActividadClinicaCursor()['horas_agenda'];

            // Una cita de 1 h en Norte y dos en Central.
            $this->citaEn($this->norte, 'confirmed');
            $this->citaEn($this->central, 'confirmed');
            $this->citaEn($this->central, 'pending');

            app()->forgetInstance(SiteDashboardScope::class);

            $this->flushSession();
            $this->actingAs($this->user('recepcion.norte@sigcm.local'));
            app(CurrentSite::class)->set($this->norte->id);
            $norte = (float) $service->valorizarActividadClinicaCursor()['horas_agenda'];

            $this->flushSession();
            $this->actingAs($this->user('recepcion@sigcm.local'));
            app(CurrentSite::class)->set($this->central->id);
            $central = (float) $service->valorizarActividadClinicaCursor()['horas_agenda'];

            expect(round($norte - $norteAntes, 2))->toBe(1.0)
                ->and(round($central - $centralAntes, 2))->toBe(2.0);
        });
    }

    public function test_super_admin_con_todas_las_sedes_ve_el_consolidado(): void
    {
        $this->inRollback(function (): void {
            $this->citaEn($this->norte, 'confirmed');
            $this->citaEn($this->central, 'confirmed');

            $this->actingAs($this->user('admin@sigcm.local'));
            app(CurrentSite::class)->set(null);

            $consolidado = app(SigcmDatabaseService::class)->valorizarActividadClinicaCursor();

            // Al menos las dos creadas aquí (la base demo puede tener más).
            expect($consolidado['citas_activas'])->toBeGreaterThanOrEqual(2);
        });
    }

    public function test_super_admin_puede_acotar_el_escritorio_a_una_sede(): void
    {
        $this->inRollback(function (): void {
            $this->citaEn($this->norte, 'confirmed');
            $this->citaEn($this->central, 'confirmed');

            $this->actingAs($this->user('admin@sigcm.local'));
            app(CurrentSite::class)->set($this->norte->id);

            $norte = app(SigcmDatabaseService::class)->valorizarActividadClinicaCursor();

            expect($norte['citas_activas'])->toBe(1);
        });
    }

    public function test_el_alcance_del_escritorio_es_nulo_solo_para_super_admin_sin_sede(): void
    {
        $this->inRollback(function (): void {
            $scope = app(SiteDashboardScope::class);

            $this->actingAs($this->user('admin@sigcm.local'));
            app(CurrentSite::class)->set(null);
            expect($scope->allowedSiteIds())->toBeNull();

            app(CurrentSite::class)->set($this->central->id);
            expect($scope->allowedSiteIds())->toBe([$this->central->id]);

            $this->flushSession();
            $this->actingAs($this->user('recepcion.norte@sigcm.local'));
            app(CurrentSite::class)->set(null);
            expect($scope->allowedSiteIds())->toBe([$this->norte->id]);
        });
    }

    public function test_el_conteo_de_medicos_activos_respeta_la_sede(): void
    {
        $this->inRollback(function (): void {
            $this->actingAs($this->user('recepcion.norte@sigcm.local'));
            app(CurrentSite::class)->set($this->norte->id);

            $norte = app(SigcmDatabaseService::class)->getDashboardSummary();

            // Sede Norte solo tiene el médico del seeder demo.
            expect($norte['medicos_count'])->toBeGreaterThanOrEqual(1);
        });
    }
}

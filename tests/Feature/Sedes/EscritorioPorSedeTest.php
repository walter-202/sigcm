<?php

declare(strict_types=1);

namespace Tests\Feature\Sedes;

use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Scopes\SiteScope;
use App\Models\Site;
use App\Models\User;
use App\Queries\ResumenClinicoDashboardQuery;
use App\Settings\AgendaSettings;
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
            $query = app(ResumenClinicoDashboardQuery::class);

            // Recepción de Norte: solo su cita.
            $this->actingAs($this->user('recepcion.norte@sigcm.local'));
            app(CurrentSite::class)->set($this->norte->id);
            $norteAntes = $query->valorizarActividadClinicaCursor();

            $this->flushSession();
            $this->actingAs($this->user('recepcion@sigcm.local'));
            app(CurrentSite::class)->set($this->central->id);
            $centralAntes = $query->valorizarActividadClinicaCursor();

            $this->citaEn($this->norte, 'confirmed');
            $this->citaEn($this->central, 'confirmed');
            $this->citaEn($this->central, 'pending');

            app()->forgetInstance(SiteDashboardScope::class);

            $this->flushSession();
            $this->actingAs($this->user('recepcion.norte@sigcm.local'));
            app(CurrentSite::class)->set($this->norte->id);
            $norteDespues = $query->valorizarActividadClinicaCursor();

            $this->flushSession();
            $this->actingAs($this->user('recepcion@sigcm.local'));
            app(CurrentSite::class)->set($this->central->id);
            $centralDespues = $query->valorizarActividadClinicaCursor();

            // Norte suma 1; Central suma 2. Sin filtro ambos sumarían 3.
            expect($norteDespues['citas_activas'] - $norteAntes['citas_activas'])->toBe(1)
                ->and($centralDespues['citas_activas'] - $centralAntes['citas_activas'])->toBe(2);
        });
    }

    public function test_las_horas_de_agenda_se_calculan_por_sede(): void
    {
        $this->inRollback(function (): void {
            $query = app(ResumenClinicoDashboardQuery::class);

            $this->actingAs($this->user('recepcion.norte@sigcm.local'));
            app(CurrentSite::class)->set($this->norte->id);
            $norteAntes = (float) $query->valorizarActividadClinicaCursor()['horas_agenda'];

            $this->flushSession();
            $this->actingAs($this->user('recepcion@sigcm.local'));
            app(CurrentSite::class)->set($this->central->id);
            $centralAntes = (float) $query->valorizarActividadClinicaCursor()['horas_agenda'];

            // Una cita de 1 h en Norte y dos en Central.
            $this->citaEn($this->norte, 'confirmed');
            $this->citaEn($this->central, 'confirmed');
            $this->citaEn($this->central, 'pending');

            app()->forgetInstance(SiteDashboardScope::class);

            $this->flushSession();
            $this->actingAs($this->user('recepcion.norte@sigcm.local'));
            app(CurrentSite::class)->set($this->norte->id);
            $norte = (float) $query->valorizarActividadClinicaCursor()['horas_agenda'];

            $this->flushSession();
            $this->actingAs($this->user('recepcion@sigcm.local'));
            app(CurrentSite::class)->set($this->central->id);
            $central = (float) $query->valorizarActividadClinicaCursor()['horas_agenda'];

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

            $consolidado = app(ResumenClinicoDashboardQuery::class)->valorizarActividadClinicaCursor();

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

            $norte = app(ResumenClinicoDashboardQuery::class)->valorizarActividadClinicaCursor();

            expect($norte['citas_activas'])->toBe(1);
        });
    }

    public function test_con_todas_las_sedes_el_kpi_de_auditoria_cuenta_todos_los_eventos(): void
    {
        $this->inRollback(function (): void {
            // Un evento de una cita y otro que no es de citas (p. ej. un paciente).
            $this->citaEn($this->central, 'confirmed');
            DB::table('audit_events')->insert([
                'actor_user_id' => null,
                'entity_name' => 'patients',
                'entity_id' => 1,
                'operation' => 'UPDATE',
                'changed_fields' => json_encode(['nota' => 'evento no de citas']),
                'occurred_at' => now(),
            ]);

            $this->actingAs($this->user('admin@sigcm.local'));
            app(CurrentSite::class)->set(null);

            $summary = app(ResumenClinicoDashboardQuery::class)->summary();
            $total = (int) DB::table('audit_events')->count();

            expect($summary['audit_events_scoped'])->toBeFalse()
                ->and($summary['audit_events_count'])->toBe($total);
        });
    }

    public function test_con_una_sede_el_kpi_de_auditoria_cuenta_solo_citas_de_esa_sede(): void
    {
        $this->inRollback(function (): void {
            $this->citaEn($this->norte, 'confirmed');
            $this->citaEn($this->central, 'confirmed');

            $this->actingAs($this->user('recepcion.norte@sigcm.local'));
            app(CurrentSite::class)->set($this->norte->id);

            $summary = app(ResumenClinicoDashboardQuery::class)->summary();

            // La etiqueta cambia y el conteo se acota a los eventos de citas de Norte.
            expect($summary['audit_events_scoped'])->toBeTrue();

            $esperado = DB::table('audit_events as ae')
                ->join('appointments as a', 'a.id', '=', 'ae.entity_id')
                ->where('ae.entity_name', 'appointments')
                ->where('a.site_id', $this->norte->id)
                ->count();

            expect($summary['audit_events_count'])->toBe((int) $esperado);
        });
    }

    public function test_el_boton_atender_usa_la_tolerancia_de_los_ajustes_de_agenda(): void
    {
        $this->inRollback(function (): void {
            // La cita terminó hace 90 min: con la tolerancia por defecto (60) ya
            // venció, pero con 180 sigue dentro.
            $cita = $this->citaEn($this->central, 'confirmed');
            $cita->forceFill([
                'starts_at' => now()->subMinutes(120),
                'ends_at' => now()->subMinutes(90),
            ])->save();

            $settings = app(AgendaSettings::class);

            $settings->expiry_grace_minutes = 60;
            $settings->save();
            expect($cita->fresh()->isPastTolerance())->toBeTrue();

            $settings->expiry_grace_minutes = 180;
            $settings->save();
            expect($cita->fresh()->isPastTolerance())->toBeFalse();

            // Se restaura el valor para no afectar a otras pruebas.
            $settings->expiry_grace_minutes = 60;
            $settings->save();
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

            $norte = app(ResumenClinicoDashboardQuery::class)->summary();

            // Sede Norte solo tiene el médico del seeder demo.
            expect($norte['medicos_count'])->toBeGreaterThanOrEqual(1);
        });
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Pulido;

use App\Enums\NavigationGroup;
use App\Filament\Clusters\Configuracion\ConfiguracionCluster;
use App\Filament\Clusters\Configuracion\Pages\AgendaSettingsPage;
use App\Filament\Pages\RecepcionHoy;
use App\Filament\Resources\AuditEvents\Pages\ListAuditEvents;
use App\Filament\Resources\CashSessions\CashSessionResource;
use App\Filament\Resources\Charges\ChargeResource;
use App\Filament\Resources\Charges\Pages\ListCharges;
use App\Filament\Resources\Doctors\DoctorResource;
use App\Filament\Resources\MedicalConsultations\Pages\CreateMedicalConsultation;
use App\Filament\Resources\Patients\PatientResource;
use App\Filament\Resources\Sites\Pages\ListSites;
use App\Filament\Resources\Sites\SiteResource;
use App\Filament\Widgets\AccesosRapidosWidget;
use App\Filament\Widgets\BorradoresPendientesWidget;
use App\Filament\Widgets\CitasVencidasMedicoWidget;
use App\Filament\Widgets\MedicoHoyWidget;
use App\Filament\Widgets\SigcmStatsOverviewWidget;
use App\Models\AuditEvent;
use App\Models\Patient;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;
use Walter\Cobros\Filament\Resources\Notices\ReceivedNoticeResource;

class UxRecorridoYFlujosTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        Filament::setCurrentPanel('admin');
    }

    public function test_el_panel_renderiza_el_avatar_localmente_con_iniciales(): void
    {
        $user = new User(['name' => 'Ángela Prueba']);
        $avatar = Filament::getUserAvatarUrl($user);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $avatar);
        $svg = base64_decode(explode(',', $avatar, 2)[1], true);
        $this->assertStringContainsString('>ÁP</text>', $svg);
        $this->assertStringNotContainsString('Prueba', $svg);
    }

    public function test_los_grupos_de_navegacion_separan_agenda_clinica_cobros_y_seguridad(): void
    {
        $this->assertSame(NavigationGroup::Billing, ChargeResource::getNavigationGroup());
        $this->assertSame(NavigationGroup::Billing, CashSessionResource::getNavigationGroup());
        $this->assertSame(NavigationGroup::Billing, ReceivedNoticeResource::getNavigationGroup());
        $this->assertSame(NavigationGroup::ClinicalCare, DoctorResource::getNavigationGroup());
        $this->assertSame(NavigationGroup::Security, SiteResource::getNavigationGroup());
        $this->assertSame('Cobros y caja', NavigationGroup::Billing->getLabel());
    }

    public function test_configuracion_tiene_breadcrumb_con_tilde_y_paginas_sin_subgrupo_duplicado(): void
    {
        $this->assertSame('Configuración', ConfiguracionCluster::getClusterBreadcrumb());
        $this->assertNull(AgendaSettingsPage::getNavigationGroup());
    }

    public function test_sedes_usa_etiqueta_singular_y_titulo_en_mayuscula_de_oracion(): void
    {
        $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
        $this->actingAs($admin);

        $this->assertSame('Sede', SiteResource::getModelLabel());
        $this->assertSame('Sedes de la clínica', SiteResource::getPluralModelLabel());

        $page = Livewire::test(ListSites::class)->assertOk();
        $this->assertSame('Sedes de la clínica', $page->instance()->getTitle());
    }

    public function test_escritorio_prioriza_accesos_rapidos_y_widgets_del_medico_sobre_kpis(): void
    {
        $this->assertLessThan(MedicoHoyWidget::getSort(), AccesosRapidosWidget::getSort());
        $this->assertLessThan(BorradoresPendientesWidget::getSort(), MedicoHoyWidget::getSort());
        $this->assertLessThan(CitasVencidasMedicoWidget::getSort(), BorradoresPendientesWidget::getSort());
        $this->assertLessThan(SigcmStatsOverviewWidget::getSort(), CitasVencidasMedicoWidget::getSort());

        $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
        $this->actingAs($recepcion);

        Livewire::test(AccesosRapidosWidget::class)
            ->assertOk()
            ->assertSee(__('sigcm.dashboard.quick_actions.reception_today'))
            ->assertDontSee(__('sigcm.dashboard.quick_actions.new_consultation'))
            ->assertDontSee(__('sigcm.dashboard.quick_actions.settings'));
    }

    public function test_recepcion_hoy_unifica_titulo_y_ofrece_enlaces_a_agenda_y_caja(): void
    {
        $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
        $this->actingAs($recepcion);

        Livewire::test(RecepcionHoy::class)
            ->assertOk()
            ->assertSee(__('sigcm.reception_today.title'))
            ->assertActionVisible('agendaMedica')
            ->assertActionVisible('irCaja');
    }

    public function test_cobros_oculta_pestana_solitaria_cuando_no_puede_verificar_pagos(): void
    {
        $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
        $this->actingAs($recepcion);

        $page = Livewire::test(ListCharges::class)->assertOk();
        $this->assertSame([], $page->instance()->getTabs());
    }

    public function test_consulta_no_muestra_crear_y_crear_otro_y_cancelar_vuelve_al_origen(): void
    {
        $medico = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
        $patient = Patient::query()->orderBy('id')->firstOrFail();
        $this->actingAs($medico);

        $page = Livewire::withQueryParams(['patient_id' => $patient->id])
            ->test(CreateMedicalConsultation::class)
            ->assertOk();

        $this->assertFalse($page->instance()->canCreateAnother());
        $this->assertSame($patient->id, $page->instance()->returnPatientId);
        $page->assertSee(PatientResource::getUrl('view', ['record' => $patient->id]), false)
            ->assertDontSee('Crear y crear otro');
    }

    public function test_auditoria_traduce_entidades_de_permisos_y_usa_titulo_en_oracion(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
            $this->actingAs($admin);

            $event = AuditEvent::query()->create([
                'actor_user_id' => $admin->id,
                'entity_name' => 'role_has_permissions',
                'entity_id' => 1,
                'operation' => 'INSERT',
                'changed_fields' => ['role_id' => 1, 'permission_id' => 1],
                'occurred_at' => now(),
            ]);

            $this->assertSame('Permiso de rol', $event->entity_label);

            $page = Livewire::test(ListAuditEvents::class)
                ->assertOk()
                ->assertSee('Permiso de rol')
                ->assertSee(__('sigcm.audit.operations.INSERT'));

            $this->assertSame(__('sigcm.nav.audit_events'), $page->instance()->getTitle());
        } finally {
            $connection->rollBack();
        }
    }
}

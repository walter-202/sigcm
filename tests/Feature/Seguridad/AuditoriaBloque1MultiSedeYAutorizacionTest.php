<?php

declare(strict_types=1);

namespace Tests\Feature\Seguridad;

use App\Filament\Clusters\Configuracion\Pages\SecuritySettingsPage;
use App\Filament\Resources\Appointments\Pages\CreateAppointment;
use App\Filament\Resources\CashSessions\CashSessionResource;
use App\Filament\Resources\MedicalConsultations\Pages\EditMedicalConsultation;
use App\Filament\Resources\Patients\Pages\ViewPatient;
use App\Filament\Resources\Patients\RelationManagers\AppointmentsRelationManager;
use App\Filament\Resources\Services\ServiceResource;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Http\Middleware\EnsureRoleMultiFactorAuthenticationIsEnabled;
use App\Livewire\SiteSwitcher;
use App\Models\Appointment;
use App\Models\AuditEvent;
use App\Models\CashSession;
use App\Models\Charge;
use App\Models\Doctor;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Service;
use App\Models\Site;
use App\Models\User;
use App\Support\Sites\ClinicTimezone;
use App\Support\Sites\CurrentSite;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Walter\Cobros\CobrosServiceProvider;

class AuditoriaBloque1MultiSedeYAutorizacionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        Filament::setCurrentPanel('admin');
    }

    /**
     * @param  callable(): void  $callback
     */
    private function enTransaccion(callable $callback): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $callback();
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * @return array{central: Site, norte: Site}
     */
    private function sedes(): array
    {
        $central = Site::query()->orderBy('id')->firstOrFail();
        $norte = Site::query()->whereKeyNot($central->id)->firstOrFail();

        return ['central' => $central, 'norte' => $norte];
    }

    private function usuarioConRolYSede(string $role, Site $site): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->syncRoles([$role]);
        $user->sites()->sync([$site->id]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->refresh();
    }

    public function test_cobros_usa_el_modelo_payment_de_la_app_con_scope_por_sede(): void
    {
        $this->assertSame(Payment::class, CobrosServiceProvider::paymentModel());

        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $recepcionNorte = $this->usuarioConRolYSede(RolesAndPermissionsSeeder::RECEPCION_ROLE, $sedes['norte']);
            $patient = Patient::factory()->create();

            $chargeCentral = Charge::query()->create([
                'payable_type' => Patient::class,
                'payable_id' => $patient->id,
                'site_id' => $sedes['central']->id,
                'concept' => 'Consulta Central',
                'amount_cents' => 10000,
                'paid_cents' => 10000,
                'currency' => 'BOB',
                'status' => 'paid',
            ]);

            $paymentCentral = Payment::query()->withoutGlobalScopes()->create([
                'charge_id' => $chargeCentral->id,
                'method' => 'cash',
                'status' => 'completed',
                'amount_cents' => 10000,
                'currency' => 'BOB',
                'completed_at' => now(),
            ]);

            $this->actingAs($recepcionNorte);
            app(CurrentSite::class)->set($sedes['norte']->id);

            $this->assertFalse(
                CobrosServiceProvider::paymentModel()::query()->whereKey($paymentCentral->id)->exists(),
                'El modelo Payment de CobrosServiceProvider debe aislar pagos de otras sedes.',
            );
        });
    }

    public function test_admin_sede_no_ve_ni_cierra_cajas_de_otra_sede(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $adminNorte = $this->usuarioConRolYSede(RolesAndPermissionsSeeder::ADMIN_SEDE_ROLE, $sedes['norte']);
            $cajeroCentral = $this->usuarioConRolYSede(RolesAndPermissionsSeeder::RECEPCION_ROLE, $sedes['central']);

            $sessionCentral = CashSession::factory()->create([
                'user_id' => $cajeroCentral->id,
                'site_id' => $sedes['central']->id,
                'status' => CashSession::STATUS_OPEN,
            ]);

            $this->actingAs($adminNorte);
            app(CurrentSite::class)->set($sedes['norte']->id);

            $this->assertFalse($adminNorte->can('view', $sessionCentral));
            $this->assertFalse($adminNorte->can('update', $sessionCentral));
            $this->assertFalse(CashSession::query()->whereKey($sessionCentral->id)->exists());
            $this->assertFalse(CashSessionResource::getEloquentQuery()->whereKey($sessionCentral->id)->exists());
        });
    }

    public function test_site_switcher_rechaza_sede_ajena_y_modo_todas_para_no_super_admin(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $recepcionNorte = $this->usuarioConRolYSede(RolesAndPermissionsSeeder::RECEPCION_ROLE, $sedes['norte']);

            $this->actingAs($recepcionNorte);
            app(CurrentSite::class)->set($sedes['norte']->id);

            Livewire::test(SiteSwitcher::class)
                ->set('siteId', $sedes['central']->id);

            $this->assertSame($sedes['norte']->id, app(CurrentSite::class)->id());

            Livewire::test(SiteSwitcher::class)
                ->set('siteId', null);

            $this->assertSame($sedes['norte']->id, app(CurrentSite::class)->id());
        });
    }

    public function test_users_table_no_deja_a_admin_sede_desactivar_y_cita_rechaza_sede_ajena(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $adminNorte = $this->usuarioConRolYSede(RolesAndPermissionsSeeder::ADMIN_SEDE_ROLE, $sedes['norte']);
            $recepcionNorte = $this->usuarioConRolYSede(RolesAndPermissionsSeeder::RECEPCION_ROLE, $sedes['norte']);

            $doctor = Doctor::query()->where('is_active', true)->orderBy('id')->firstOrFail();
            $doctor->sites()->syncWithoutDetaching([$sedes['norte']->id]);
            $patient = Patient::factory()->create(['is_active' => true]);

            $this->actingAs($adminNorte);
            app(CurrentSite::class)->set($sedes['norte']->id);

            Livewire::test(ListUsers::class)
                ->assertTableActionHidden('alternarAcceso', $recepcionNorte);

            $day = app(ClinicTimezone::class)->now()->addDays(2);
            while ($day->isSunday()) {
                $day = $day->addDay();
            }

            // Con varias sedes asignadas (norte + otra) intentando enviar `central` (no asignada),
            // el servidor rechaza explícitamente `site_id`.
            $otraSede = Site::factory()->create(['is_active' => true]);
            $adminNorte->sites()->sync([$sedes['norte']->id, $otraSede->id]);
            $doctor->sites()->syncWithoutDetaching([$sedes['norte']->id, $otraSede->id]);
            app(CurrentSite::class)->forgetAvailable();
            app(CurrentSite::class)->set(null);

            Livewire::test(CreateAppointment::class)
                ->fillForm([
                    'patient_id' => $patient->id,
                    'doctor_id' => $doctor->id,
                    'site_id' => $sedes['central']->id,
                    'starts_at' => $day->setTime(10, 0)->format('Y-m-d H:i:s'),
                    'ends_at' => $day->setTime(10, 30)->format('Y-m-d H:i:s'),
                    'status' => 'pending',
                ])
                ->call('create')
                ->assertHasFormErrors(['site_id']);
        });
    }

    public function test_rutas_de_impresion_exigen_mfa_cuenta_activa_y_auditan_lectura_cross_sede(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $medicoNorte = $this->usuarioConRolYSede(RolesAndPermissionsSeeder::MEDICO_ROLE, $sedes['norte']);
            $doctor = Doctor::factory()->create(['user_id' => $medicoNorte->id, 'is_active' => true]);
            $patient = Patient::factory()->create();

            $appointmentCentral = Appointment::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'site_id' => $sedes['central']->id,
                'starts_at' => now()->subDays(2),
                'ends_at' => now()->subDays(2)->addMinutes(30),
                'status' => 'completed',
            ]);

            $consultation = MedicalConsultation::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'appointment_id' => $appointmentCentral->id,
            ]);

            // Con middleware MFA reactivado, médico sin MFA no puede abrir la impresión directa
            $this->withMiddleware(EnsureRoleMultiFactorAuthenticationIsEnabled::class);
            $this->actingAs($medicoNorte);
            $this->get(route('sigcm.print.consultation', $consultation))
                ->assertRedirect();

            // Cuenta desactivada recibe 403
            $this->withoutMiddleware(EnsureRoleMultiFactorAuthenticationIsEnabled::class);
            $medicoNorte->forceFill(['is_active' => false])->save();
            $this->get(route('sigcm.print.consultation', $consultation))
                ->assertForbidden();

            // Cuenta activa auditada en lectura cross-sede al imprimir
            $medicoNorte->forceFill(['is_active' => true])->save();
            $this->flushSession();
            $this->actingAs($medicoNorte);
            $this->get(route('sigcm.print.consultation', $consultation))
                ->assertOk();

            $this->assertTrue(AuditEvent::query()
                ->where('actor_user_id', $medicoNorte->id)
                ->where('entity_name', 'medical_consultations')
                ->where('entity_id', $consultation->id)
                ->where('operation', 'READ')
                ->exists());
        });
    }

    public function test_security_settings_lista_admin_sede_y_service_resource_delega_en_shield(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $superAdmin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();

            $this->actingAs($superAdmin);
            $securityPage = Livewire::test(SecuritySettingsPage::class)->assertOk();
            $rolesField = $securityPage->instance()->getSchema('form')->getFlatFields()['mfa_required_roles'];
            $this->assertArrayHasKey(RolesAndPermissionsSeeder::ADMIN_SEDE_ROLE, $rolesField->getOptions());

            // Un rol personalizado con Create:Service / Update:Service habilitado por Shield
            // puede operar ServiceResource sin tener el rol fijo `super_admin`.
            $customCatalogRole = Role::firstOrCreate(['name' => 'gestor_catalogo', 'guard_name' => 'web']);
            $customCatalogRole->syncPermissions([
                Permission::findOrCreate('ViewAny:Service', 'web'),
                Permission::findOrCreate('View:Service', 'web'),
                Permission::findOrCreate('Create:Service', 'web'),
                Permission::findOrCreate('Update:Service', 'web'),
            ]);

            $customUser = $this->usuarioConRolYSede('gestor_catalogo', $sedes['central']);
            $service = Service::factory()->create();

            $this->flushSession();
            $this->actingAs($customUser);

            $this->assertTrue(ServiceResource::canCreate());
            $this->assertTrue(ServiceResource::canEdit($service));
        });
    }

    public function test_medico_no_ve_ni_opera_citas_ajenas_en_relation_manager_ni_al_editar_consulta(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $medicoUno = $this->usuarioConRolYSede(RolesAndPermissionsSeeder::MEDICO_ROLE, $sedes['central']);
            $doctorUno = Doctor::factory()->create(['user_id' => $medicoUno->id, 'is_active' => true]);
            $doctorDos = Doctor::query()->whereKeyNot($doctorUno->id)->firstOrFail();
            $patient = Patient::factory()->create();

            $citaAjena = Appointment::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctorDos->id,
                'site_id' => $sedes['central']->id,
                'starts_at' => now()->addDays(2),
                'ends_at' => now()->addDays(2)->addMinutes(30),
                'status' => 'pending',
            ]);

            $draft = MedicalConsultation::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctorUno->id,
                'status' => 'draft',
                'chief_complaint' => 'Borrador propio',
            ]);

            $this->actingAs($medicoUno);

            Livewire::test(AppointmentsRelationManager::class, [
                'ownerRecord' => $patient,
                'pageClass' => ViewPatient::class,
            ])
                ->assertCanNotSeeTableRecords([$citaAjena]);

            Livewire::test(EditMedicalConsultation::class, ['record' => $draft->getRouteKey()])
                ->set('data.appointment_id', $citaAjena->id)
                ->call('save')
                ->assertHasFormErrors(['appointment_id']);
        });
    }
}

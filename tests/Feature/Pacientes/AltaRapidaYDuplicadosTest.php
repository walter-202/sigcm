<?php

declare(strict_types=1);

namespace Tests\Feature\Pacientes;

use App\Actions\Patients\CrearPacienteRapido;
use App\Enums\AppointmentStatus;
use App\Enums\DocumentType;
use App\Filament\Pages\RecepcionHoy;
use App\Filament\Resources\Appointments\Pages\CreateAppointment;
use App\Filament\Resources\Patients\Pages\CreatePatient;
use App\Filament\Resources\Patients\PatientResource;
use App\Filament\Widgets\MedicoHoyWidget;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Site;
use App\Models\User;
use App\Queries\PacienteDuplicadoQuery;
use App\Support\Sites\ClinicTimezone;
use App\Support\Sites\CurrentSite;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AltaRapidaYDuplicadosTest extends TestCase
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

    private function nextBusinessDay(): CarbonImmutable
    {
        $day = app(ClinicTimezone::class)->now()->addDays(2)->startOfDay();

        while ($day->isSunday()) {
            $day = $day->addDay();
        }

        return $day;
    }

    public function test_selector_de_paciente_busca_por_telefono_y_formatea_etiqueta(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $site = Site::query()->orderBy('id')->firstOrFail();
            $recepcion->sites()->sync([$site->id]);
            app(CurrentSite::class)->set($site->id);

            $patient = Patient::factory()->create([
                'first_names' => 'Lucía',
                'last_names' => 'Paredes',
                'document_type' => DocumentType::Ci->value,
                'document_number' => '8745123',
                'phone' => '+59177889900',
                'birth_date' => now()->subYears(48)->subDay()->toDateString(),
                'is_active' => true,
            ]);

            $this->assertSame(
                'Lucía Paredes · CI 8745123 · 48 años',
                app(PacienteDuplicadoQuery::class)->formatOptionLabel($patient),
            );

            $this->actingAs($recepcion);

            $component = Livewire::test(CreateAppointment::class)->assertOk();
            $results = $component->instance()->callSchemaComponentMethod(
                'form.patient_id',
                'getSearchResultsForJs',
                ['search' => '77889900'],
            );

            $this->assertIsArray($results);
            $matched = collect($results)->firstWhere('value', (string) $patient->getKey());
            $this->assertNotNull($matched);
            $this->assertSame('Lucía Paredes · CI 8745123 · 48 años', $matched['label']);
        });
    }

    public function test_alta_rapida_desde_cita_crea_paciente_y_permite_agendar(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $site = Site::query()->orderBy('id')->firstOrFail();
            $recepcion->sites()->sync([$site->id]);
            app(CurrentSite::class)->set($site->id);

            $doctor = Doctor::query()->where('is_active', true)->orderBy('id')->firstOrFail();
            $doctor->sites()->syncWithoutDetaching([$site->id]);

            $this->actingAs($recepcion);

            $day = $this->nextBusinessDay();

            $component = Livewire::test(CreateAppointment::class)
                ->callAction(
                    TestAction::make('createOption')->schemaComponent('patient_id'),
                    data: [
                        'document_type' => DocumentType::Ci->value,
                        'document_number' => '99887766',
                        'first_names' => 'Camila',
                        'last_names' => 'Vargas Torrico',
                        'phone' => '76543219',
                        'birth_date' => '1994-05-10',
                    ],
                )
                ->assertHasNoActionErrors();

            $created = Patient::query()
                ->where('document_type', DocumentType::Ci->value)
                ->where('document_number', '99887766')
                ->first();

            $this->assertNotNull($created);
            $this->assertSame('+59176543219', $created->phone);

            $component
                ->fillForm([
                    'patient_id' => $created->getKey(),
                    'doctor_id' => $doctor->getKey(),
                    'starts_at' => $day->setTime(10, 0)->format('Y-m-d H:i:s'),
                    'ends_at' => $day->setTime(10, 30)->format('Y-m-d H:i:s'),
                    'status' => AppointmentStatus::Pending->value,
                    'reason' => 'Consulta por alta rápida #20',
                ])
                ->call('create')
                ->assertHasNoFormErrors();

            $this->assertTrue(Appointment::query()
                ->where('patient_id', $created->getKey())
                ->where('doctor_id', $doctor->getKey())
                ->where('reason', 'Consulta por alta rápida #20')
                ->exists());
        });
    }

    public function test_duplicado_exacto_de_documento_bloquea_alta_y_muestra_enlace_a_ficha(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $existing = Patient::factory()->create([
                'first_names' => 'Marcos',
                'last_names' => 'Choque Nina',
                'document_type' => DocumentType::Ci->value,
                'document_number' => '6543210',
                'phone' => '+59171112233',
            ]);

            $this->actingAs($recepcion);

            // Defensa directa en la Action de servidor
            $thrown = null;
            try {
                app(CrearPacienteRapido::class)->handle([
                    'document_type' => DocumentType::Ci->value,
                    'document_number' => '6543210',
                    'first_names' => 'Otro',
                    'last_names' => 'Nombre',
                    'phone' => '71119999',
                ]);
            } catch (ValidationException $exception) {
                $thrown = $exception;
            }
            $this->assertNotNull($thrown);

            // En la UI del paciente, el Callout de bloqueo muestra el enlace a su ficha y bloquea al guardar
            Livewire::test(CreatePatient::class)
                ->fillForm([
                    'first_names' => 'Otro',
                    'last_names' => 'Nombre',
                    'document_type' => DocumentType::Ci->value,
                    'document_number' => '6543210',
                    'phone' => '71119999',
                ])
                ->assertSee(__('sigcm.patients.duplicates.document_block_heading'))
                ->assertSee(__('sigcm.patients.duplicates.view_existing', ['name' => $existing->full_name]))
                ->assertSee(PatientResource::getUrl('view', ['record' => $existing]))
                ->call('create')
                ->assertHasFormErrors(['document_number']);
        });
    }

    public function test_posible_duplicado_por_nombre_fecha_o_telefono_advierte_sin_bloquear(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $existing = Patient::factory()->create([
                'first_names' => 'Sofía',
                'last_names' => 'Rojas Apaza',
                'document_type' => DocumentType::Ci->value,
                'document_number' => '7123450',
                'birth_date' => '1991-08-14',
                'phone' => '+59174445566',
            ]);

            $this->actingAs($recepcion);

            Livewire::test(CreatePatient::class)
                ->fillForm([
                    'first_names' => 'Sofia',
                    'last_names' => 'Rojas Apaza',
                    'document_type' => DocumentType::Ci->value,
                    'document_number' => '7123999',
                    'birth_date' => '1991-08-14',
                    'phone' => '74445566',
                ])
                ->assertSee(__('sigcm.patients.duplicates.possible_heading'))
                ->assertSee(__('sigcm.patients.duplicates.view_existing', ['name' => $existing->full_name]))
                ->assertSee(PatientResource::getUrl('view', ['record' => $existing]))
                ->call('create')
                ->assertHasNoFormErrors();

            $this->assertDatabaseHas('patients', [
                'document_type' => DocumentType::Ci->value,
                'document_number' => '7123999',
            ]);
        });
    }

    public function test_espacios_por_rol_obedecen_permisos_filament_shield_y_no_roles_fijos(): void
    {
        $this->enTransaccion(function (): void {
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $customRecepRole = Role::firstOrCreate(['name' => 'coordinador_piso', 'guard_name' => 'web']);
            $customRecepRole->syncPermissions([
                Permission::findOrCreate('ViewAny:Appointment', 'web'),
                Permission::findOrCreate('View:RecepcionHoy', 'web'),
            ]);

            $customNoAccessRole = Role::firstOrCreate(['name' => 'lectura_minima', 'guard_name' => 'web']);
            $customNoAccessRole->syncPermissions([
                Permission::findOrCreate('ViewAny:Appointment', 'web'),
            ]);

            $customUser = User::factory()->create(['is_active' => true]);
            $customUser->assignRole($customRecepRole);

            $site = Site::query()->orderBy('id')->firstOrFail();
            $customUser->sites()->sync([$site->id]);

            $this->actingAs($customUser);
            $this->assertTrue(RecepcionHoy::canAccess());
            $this->get('/admin/recepcion-hoy')->assertOk();

            $customUser->syncRoles([$customNoAccessRole]);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->assertFalse(RecepcionHoy::canAccess());

            // Rol personalizado con permiso Shield + Doctor vinculado ve el escritorio médico
            $customClinicalRole = Role::firstOrCreate(['name' => 'especialista_externo', 'guard_name' => 'web']);
            $customClinicalRole->syncPermissions([
                Permission::findOrCreate('View:MedicoHoyWidget', 'web'),
            ]);

            $clinicalUser = User::factory()->create(['is_active' => true]);
            $clinicalUser->assignRole($customClinicalRole);
            Doctor::factory()->create([
                'user_id' => $clinicalUser->id,
                'is_active' => true,
            ]);

            $this->flushSession();
            $this->actingAs($clinicalUser);
            $this->assertTrue(MedicoHoyWidget::canView());

            $customClinicalRole->revokePermissionTo('View:MedicoHoyWidget');
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->assertFalse(MedicoHoyWidget::canView());
        });
    }
}

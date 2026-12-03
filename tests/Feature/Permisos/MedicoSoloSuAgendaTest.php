<?php

declare(strict_types=1);

namespace Tests\Feature\Permisos;

use App\Enums\AppointmentStatus;
use App\Filament\Pages\AgendaMedicaPage;
use App\Filament\Resources\MedicalConsultations\Pages\CreateMedicalConsultation;
use App\Filament\Widgets\AgendaCalendarWidget;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Models\User;
use App\Policies\AppointmentPolicy;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * P1-D: alcance del médico sobre la agenda.
 *
 * El Dr. Mendoza veía las citas de todos y podía Atender, Pasar a sala,
 * Reprogramar, No asistió y Cancelar en citas del Dr. Torrez. La regla es:
 * ve el resto en modo lectura y **solo opera sobre sus propias citas**.
 */
class MedicoSoloSuAgendaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        DB::purge('pgsql_asistente');
        Filament::setCurrentPanel('admin');
    }

    /**
     * @param  callable(): void  $test
     */
    private function enTransaccion(callable $test): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $test();
        } finally {
            $connection->rollBack();
        }
    }

    private function medicoConPerfil(string $email): User
    {
        /** @var User $user */
        $user = User::query()->where('email', $email)->firstOrFail();
        $user->syncRoles(['medico']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->refresh();
    }

    private function citaDe(Doctor $doctor): Appointment
    {
        return Appointment::factory()->create([
            'patient_id' => Patient::query()->orderBy('id')->value('id'),
            'doctor_id' => $doctor->id,
            'site_id' => $doctor->sites()->value('sites.id'),
            'status' => AppointmentStatus::Confirmed,
        ]);
    }

    public function test_el_medico_solo_actualiza_sus_propias_citas(): void
    {
        $this->enTransaccion(function (): void {
            $medico = $this->medicoConPerfil('medico@sigcm.local');
            $propio = Doctor::query()->where('user_id', $medico->id)->firstOrFail();
            $otro = Doctor::query()->whereKeyNot($propio->id)->firstOrFail();

            $suya = $this->citaDe($propio);
            $ajena = $this->citaDe($otro);

            $this->actingAs($medico);

            $this->assertTrue($medico->can('update', $suya), 'Debe poder operar sobre su propia cita.');
            $this->assertFalse(
                $medico->can('update', $ajena),
                'Un médico no debe operar sobre la cita de otro médico.',
            );

            // Decisión de Walter: tampoco puede verla. La agenda ajena no está
            // en modo lectura: no existe para él.
            $this->assertFalse(
                $medico->can('view', $ajena),
                'Un médico no ve la cita de otro médico, ni siquiera por URL.',
            );
        });
    }

    public function test_el_medico_no_cancela_ni_reprograma_una_cita_ajena(): void
    {
        $this->enTransaccion(function (): void {
            $medico = $this->medicoConPerfil('medico@sigcm.local');
            $propio = Doctor::query()->where('user_id', $medico->id)->firstOrFail();
            $otro = Doctor::query()->whereKeyNot($propio->id)->firstOrFail();
            $ajena = $this->citaDe($otro);

            $this->actingAs($medico);

            // Las acciones de la tabla y del calendario se autorizan con
            // `update`, así que quedan ocultas y bloqueadas en servidor.
            Livewire::test(AgendaCalendarWidget::class)
                ->assertActionHidden('cancelarCita')
                ->assertActionHidden('reprogramarCita');
        });
    }

    public function test_recepcion_y_super_admin_conservan_su_alcance(): void
    {
        $this->enTransaccion(function (): void {
            /** @var User $recepcion */
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $recepcion->syncRoles(['recepcion']);
            /** @var User $admin */
            $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
            $admin->syncRoles(['super_admin']);
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $otro = Doctor::query()->orderBy('id')->firstOrFail();
            $cita = $this->citaDe($otro);

            $this->actingAs($recepcion->refresh());
            $this->assertTrue(
                $recepcion->can('update', $cita),
                'Recepción sigue operando sobre las citas de su sede.',
            );

            $this->actingAs($admin->refresh());
            $this->assertTrue($admin->can('update', $cita), 'super_admin conserva su alcance.');
        });
    }

    public function test_la_agenda_abre_filtrada_al_propio_medico(): void
    {
        $this->enTransaccion(function (): void {
            $medico = $this->medicoConPerfil('medico@sigcm.local');
            $propio = Doctor::query()->where('user_id', $medico->id)->firstOrFail();

            $this->actingAs($medico);

            $page = Livewire::test(AgendaMedicaPage::class)->instance();

            $this->assertSame((int) $propio->id, $page->doctorId, 'La agenda debe abrir en su propia agenda.');
        });
    }

    public function test_el_medico_no_abre_la_consulta_de_una_cita_ajena(): void
    {
        $this->enTransaccion(function (): void {
            $medico = $this->medicoConPerfil('medico@sigcm.local');
            $propio = Doctor::query()->where('user_id', $medico->id)->firstOrFail();
            $otro = Doctor::query()->whereKeyNot($propio->id)->firstOrFail();
            $ajena = $this->citaDe($otro);
            $patient = Patient::query()->orderBy('id')->firstOrFail();

            $this->actingAs($medico);

            // Aunque la acción de la tabla esté oculta, el formulario recibe el
            // `appointment_id` por URL: el servidor lo vuelve a validar.
            Livewire::test(CreateMedicalConsultation::class)
                ->fillForm([
                    'patient_id' => $patient->id,
                    'appointment_id' => $ajena->id,
                    'occurred_at' => now()->subMinutes(5)->format('Y-m-d H:i:s'),
                    'chief_complaint' => 'Intento de consulta sobre cita ajena',
                ])
                ->call('create')
                ->assertHasFormErrors(['appointment_id']);

            $this->assertSame(
                0,
                MedicalConsultation::query()
                    ->where('appointment_id', $ajena->id)
                    ->where('chief_complaint', 'Intento de consulta sobre cita ajena')
                    ->count(),
                'No debe crearse la consulta sobre una cita ajena.',
            );
        });
    }

    public function test_el_medico_si_abre_la_consulta_de_su_cita(): void
    {
        $this->enTransaccion(function (): void {
            $medico = $this->medicoConPerfil('medico@sigcm.local');
            $propio = Doctor::query()->where('user_id', $medico->id)->firstOrFail();
            $suya = $this->citaDe($propio);
            $patient = Patient::query()->orderBy('id')->firstOrFail();

            $this->actingAs($medico);

            Livewire::test(CreateMedicalConsultation::class)
                ->fillForm([
                    'patient_id' => $patient->id,
                    'appointment_id' => $suya->id,
                    'occurred_at' => now()->subMinutes(5)->format('Y-m-d H:i:s'),
                    'chief_complaint' => 'Consulta legítima del médico titular',
                ])
                ->call('create')
                ->assertHasNoFormErrors();

            $this->assertSame(
                1,
                MedicalConsultation::query()
                    ->where('appointment_id', $suya->id)
                    ->where('chief_complaint', 'Consulta legítima del médico titular')
                    ->count(),
            );
        });
    }

    public function test_la_policy_documenta_que_un_medico_no_opera_citas_ajenas(): void
    {
        $this->enTransaccion(function (): void {
            $medico = $this->medicoConPerfil('medico@sigcm.local');
            $propio = Doctor::query()->where('user_id', $medico->id)->firstOrFail();
            $otro = Doctor::query()->whereKeyNot($propio->id)->firstOrFail();

            $this->assertTrue(AppointmentPolicy::isDoctor($medico));
            $this->assertTrue(AppointmentPolicy::canActOnAppointment($medico, $this->citaDe($propio)));
            $this->assertFalse(AppointmentPolicy::canActOnAppointment($medico, $this->citaDe($otro)));

            // Recepción no tiene perfil médico: no se le acota por médico.
            /** @var User $recepcion */
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $this->assertFalse(AppointmentPolicy::isDoctor($recepcion));
            $this->assertTrue(AppointmentPolicy::canActOnAppointment($recepcion, $this->citaDe($otro)));

            // La cita sigue naciendo sin consulta y en estado agendable.
            $this->assertSame(AppointmentStatus::Confirmed, $this->citaDe($otro)->currentStatus());
        });
    }
}

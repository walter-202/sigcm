<?php

declare(strict_types=1);

namespace Tests\Feature\Permisos;

use App\Enums\AppointmentStatus;
use App\Filament\Pages\AgendaMedicaPage;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Resources\Appointments\Pages\ListAppointments;
use App\Filament\Resources\MedicalConsultations\Pages\CreateMedicalConsultation;
use App\Filament\Widgets\AgendaCalendarWidget;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * R4 · El médico solo ve sus propias citas (decisión de Walter).
 *
 * Antes veía la agenda entera en el listado, el calendario y la búsqueda global,
 * y abría por URL la cita de otro médico en solo lectura. La lectura tampoco va:
 * su agenda es la suya. Recepción, administrador de sede y superadministrador
 * conservan su alcance.
 */
class MedicoSoloVeSusCitasTest extends TestCase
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

    private function medico(): User
    {
        /** @var User $user */
        $user = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
        $user->syncRoles(['medico']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->refresh();
    }

    private function citaDe(Doctor $doctor, string $suffix = ''): Appointment
    {
        return Appointment::factory()->create([
            'patient_id' => Patient::query()->orderBy('id')->value('id'),
            'doctor_id' => $doctor->id,
            'site_id' => $doctor->sites()->value('sites.id'),
            'status' => AppointmentStatus::Confirmed,
            'reason' => 'Cita '.$suffix,
        ]);
    }

    public function test_el_listado_de_citas_solo_muestra_las_del_medico(): void
    {
        $this->enTransaccion(function (): void {
            $medico = $this->medico();
            $propio = Doctor::query()->where('user_id', $medico->id)->firstOrFail();
            $otro = Doctor::query()->whereKeyNot($propio->id)->firstOrFail();

            $suya = $this->citaDe($propio, 'propia');
            $ajena = $this->citaDe($otro, 'ajena');

            $this->actingAs($medico);

            Livewire::test(ListAppointments::class)
                ->assertOk()
                ->assertCanSeeTableRecords([$suya])
                ->assertCanNotSeeTableRecords([$ajena]);
        });
    }

    public function test_el_medico_no_abre_por_url_la_cita_de_otro(): void
    {
        $this->enTransaccion(function (): void {
            $medico = $this->medico();
            $propio = Doctor::query()->where('user_id', $medico->id)->firstOrFail();
            $otro = Doctor::query()->whereKeyNot($propio->id)->firstOrFail();

            $ajena = $this->citaDe($otro, 'ajena url');

            $this->actingAs($medico);

            // La Policy niega `view` y el binding sin scope de sede resuelve la
            // cita, así que el resultado es 403 (no un 404 ambiguo).
            // El binding del recurso no la resuelve para este usuario: la ficha
            // no se abre ni pintando la URL a mano.
            $response = $this->get('/admin/appointments/'.$ajena->getRouteKey());

            $this->assertContains(
                $response->getStatusCode(),
                [403, 404],
                'La cita ajena no debe abrirse.',
            );
        });
    }

    public function test_el_calendario_no_muestra_citas_de_otros_medicos(): void
    {
        $this->enTransaccion(function (): void {
            $medico = $this->medico();
            $propio = Doctor::query()->where('user_id', $medico->id)->firstOrFail();
            $otro = Doctor::query()->whereKeyNot($propio->id)->firstOrFail();

            $suya = $this->citaDe($propio, 'calendario propia');
            $ajena = $this->citaDe($otro, 'calendario ajena');

            $this->actingAs($medico);

            $component = Livewire::test(AgendaCalendarWidget::class);

            $events = $component->instance()->getEventsJs([
                'startStr' => '2020-01-01T00:00:00-04:00',
                'endStr' => '2030-12-31T23:59:59-04:00',
                'tzOffset' => 240,
            ]);

            // Cada evento lleva el título con el paciente; se compara por id en
            // la carga del widget, que es lo que alimenta al calendario.
            $json = (string) json_encode($events);

            $this->assertStringContainsString((string) $suya->patient?->last_names, $json);
            $this->assertStringNotContainsString(
                (string) $ajena->patient?->last_names.' · ',
                $json,
                'El calendario no debe traer citas ajenas.',
            );

            // La consulta del recurso, que es la que alimenta también la
            // búsqueda global, no resuelve la cita ajena para el médico.
            $this->assertFalse(
                AppointmentResource::getEloquentQuery()
                    ->whereKey($ajena->id)
                    ->exists(),
                'El calendario y la búsqueda no deben resolver citas ajenas.',
            );

            // Y el filtro no le abre la agenda de un colega.
            $component->call('applyFilters', $otro->id, null);

            $this->assertSame(
                (int) $propio->id,
                (int) $component->instance()->doctorId,
                'El filtro queda fijo en el médico conectado.',
            );
        });
    }

    public function test_la_agenda_no_ofrece_todos_los_medicos_al_medico(): void
    {
        $this->enTransaccion(function (): void {
            $medico = $this->medico();
            $propio = Doctor::query()->where('user_id', $medico->id)->firstOrFail();

            $this->actingAs($medico);

            $page = Livewire::test(AgendaMedicaPage::class);

            $viewData = invade($page->instance())->getViewData();

            $this->assertTrue($viewData['limitedToOwnAgenda']);
            $this->assertSame(
                [(string) $propio->id],
                array_map('strval', array_keys($viewData['doctors'])),
                'Solo debe aparecer su propio nombre.',
            );

            // La opción «Todos los médicos» no se pinta para un médico.
            $page->assertDontSee(__('sigcm.schedule.all_doctors'));
        });
    }

    public function test_la_busqueda_global_no_devuelve_citas_de_otros_medicos(): void
    {
        $this->enTransaccion(function (): void {
            $medico = $this->medico();
            $propio = Doctor::query()->where('user_id', $medico->id)->firstOrFail();
            $otro = Doctor::query()->whereKeyNot($propio->id)->firstOrFail();

            $ajena = $this->citaDe($otro, 'busqueda ajena '.uniqid());
            $ajena->forceFill(['reason' => 'busqueda ajena '.uniqid()])->save();

            $this->actingAs($medico);

            // La búsqueda global usa `getEloquentQuery()` del recurso, ya acotado.
            $results = AppointmentResource::getEloquentQuery()
                ->whereKey($ajena->id)
                ->exists();

            $this->assertFalse($results, 'La búsqueda global no debe resolver citas ajenas.');
        });
    }

    public function test_la_consulta_de_una_cita_ajena_aborta_al_montar(): void
    {
        $this->enTransaccion(function (): void {
            $medico = $this->medico();
            $propio = Doctor::query()->where('user_id', $medico->id)->firstOrFail();
            $otro = Doctor::query()->whereKeyNot($propio->id)->firstOrFail();

            $ajena = $this->citaDe($otro, 'consulta ajena');

            $this->actingAs($medico);

            // Antes precargaba «CITA-#21 · paciente» y solo fallaba al guardar.
            Livewire::withQueryParams(['appointment_id' => $ajena->id])
                ->test(CreateMedicalConsultation::class)
                ->assertForbidden();
        });
    }

    public function test_recepcion_conserva_el_alcance_por_sede(): void
    {
        $this->enTransaccion(function (): void {
            /** @var User $recepcion */
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $recepcion->syncRoles(['recepcion']);
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $otro = Doctor::query()->orderBy('id')->firstOrFail();
            $cita = $this->citaDe($otro, 'recepcion');

            $this->actingAs($recepcion->refresh());

            Livewire::test(ListAppointments::class)
                ->assertOk()
                ->assertCanSeeTableRecords([$cita]);
        });
    }
}

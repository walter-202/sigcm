<?php

declare(strict_types=1);

namespace Tests\Feature\Recepcion;

use App\Enums\AppointmentStatus;
use App\Filament\Pages\RecepcionHoy;
use App\Models\Appointment;
use App\Models\AuditEvent;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\Site;
use App\Models\User;
use App\Queries\EscritorioMedicoQuery;
use App\Queries\RecepcionHoyQuery;
use App\Support\Sites\ClinicTimezone;
use App\Support\Sites\CurrentSite;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class RecepcionHoyTest extends TestCase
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

    private function usuario(string $email): User
    {
        return User::query()->where('email', $email)->firstOrFail();
    }

    public function test_recepcion_y_super_admin_acceden_y_medico_recibe_403(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = $this->usuario('recepcion@sigcm.local');
            $admin = $this->usuario('admin@sigcm.local');
            $medico = $this->usuario('medico@sigcm.local');

            $this->actingAs($recepcion);
            $this->assertTrue(RecepcionHoy::canAccess());
            $this->get('/admin/recepcion-hoy')
                ->assertOk()
                ->assertSee(__('sigcm.reception_today.title'));

            $this->flushSession();
            $this->actingAs($admin);
            $this->assertTrue(RecepcionHoy::canAccess());
            $this->get('/admin/recepcion-hoy')->assertOk();

            $this->flushSession();
            $this->actingAs($medico);
            $this->assertFalse(RecepcionHoy::canAccess());
            $this->get('/admin/recepcion-hoy')->assertForbidden();
        });
    }

    public function test_muestra_citas_de_hoy_de_la_sede_actual_alergias_activas_y_contadores(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = $this->usuario('recepcion@sigcm.local');
            $central = Site::query()->orderBy('id')->firstOrFail();
            $norte = Site::query()->whereKeyNot($central->id)->first();
            $recepcion->sites()->sync([$central->id]);

            $doctor = Doctor::query()->orderBy('id')->firstOrFail();
            $doctor->sites()->syncWithoutDetaching([$central->id]);

            $patientWithAllergy = Patient::factory()->create();
            PatientAllergy::factory()->create([
                'patient_id' => $patientWithAllergy->id,
                'substance' => 'AmoxicilinaTest',
                'severity' => 'severe',
                'clinical_status' => 'active',
            ]);
            PatientAllergy::factory()->create([
                'patient_id' => $patientWithAllergy->id,
                'substance' => 'PolvoInactivo',
                'clinical_status' => 'resolved',
            ]);

            $otherPatient = Patient::factory()->create();
            $this->travelTo(now()->setDate(2030, 1, 7)->setTime(12, 0));
            $localNow = app(ClinicTimezone::class)->now();
            $anchor = $localNow->subMinutes(20);

            $todayInRoom = Appointment::factory()->create([
                'patient_id' => $patientWithAllergy->id,
                'doctor_id' => $doctor->id,
                'site_id' => $central->id,
                'starts_at' => $anchor,
                'ends_at' => $anchor->addMinutes(20),
                'status' => AppointmentStatus::CheckedIn,
            ]);

            $tomorrowAppointment = Appointment::factory()->create([
                'patient_id' => $otherPatient->id,
                'doctor_id' => $doctor->id,
                'site_id' => $central->id,
                'starts_at' => $localNow->addDays(2)->setTime(10, 0),
                'ends_at' => $localNow->addDays(2)->setTime(10, 30),
                'status' => AppointmentStatus::Confirmed,
            ]);

            $foreignSiteAppointment = $norte instanceof Site
                ? Appointment::factory()->create([
                    'patient_id' => $otherPatient->id,
                    'doctor_id' => $doctor->id,
                    'site_id' => $norte->id,
                    'starts_at' => $anchor->addMinutes(25),
                    'ends_at' => $anchor->addMinutes(45),
                    'status' => AppointmentStatus::Confirmed,
                ])
                : null;

            $this->actingAs($recepcion);
            app(CurrentSite::class)->set($central->id);

            $page = Livewire::test(RecepcionHoy::class)
                ->assertOk()
                ->assertCanSeeTableRecords([$todayInRoom])
                ->assertCanNotSeeTableRecords(array_values(array_filter([$tomorrowAppointment, $foreignSiteAppointment])))
                ->assertSee('AmoxicilinaTest')
                ->assertDontSee('PolvoInactivo')
                ->assertSee(__('sigcm.reception_today.counters.in_room'))
                ->assertSee(__('sigcm.reception_today.counters.expired_today'));

            $this->assertNotNull(RecepcionHoy::getNavigationBadge());
            $page->assertSee((string) app(RecepcionHoyQuery::class)->checkedInCountToday());
        });
    }

    public function test_ambos_paneles_y_contadores_usan_el_dia_de_la_sede_hasta_la_medianoche_exclusiva(): void
    {
        $this->enTransaccion(function (): void {
            $this->travelTo(now()->setDate(2030, 1, 7)->setTime(12, 0));
            $this->actingAs($this->usuario('recepcion@sigcm.local'));
            $site = Site::query()->orderBy('id')->firstOrFail();
            app(CurrentSite::class)->set($site->id);
            $doctor = Doctor::factory()->create();
            $create = fn (string $time, AppointmentStatus $status): Appointment => Appointment::factory()->create([
                'doctor_id' => $doctor->id,
                'site_id' => $site->id,
                'starts_at' => $time,
                'ends_at' => CarbonImmutable::parse($time)->addMinutes(10),
                'status' => $status,
            ]);

            $reception = app(RecepcionHoyQuery::class);
            $inRoom = $reception->checkedInCountToday();
            $expired = $reception->expiredCountToday();
            $first = $create('2030-01-07 00:00:00', AppointmentStatus::CheckedIn);
            $create('2030-01-07 00:30:00', AppointmentStatus::Expired);
            $last = $create('2030-01-07 23:50:00', AppointmentStatus::Confirmed);
            $next = $create('2030-01-08 00:00:00', AppointmentStatus::Confirmed);
            $create('2030-01-08 00:35:00', AppointmentStatus::CheckedIn);
            $create('2030-01-08 01:00:00', AppointmentStatus::CheckedIn);
            $create('2030-01-08 01:30:00', AppointmentStatus::Expired);
            $create('2030-01-08 02:00:00', AppointmentStatus::Expired);

            $this->assertEqualsCanonicalizing([$first->id, $last->id], app(EscritorioMedicoQuery::class)
                ->todayAppointments($doctor->id)->pluck('id')->all());
            $this->assertSame($inRoom + 1, $reception->checkedInCountToday());
            $this->assertSame($expired + 1, $reception->expiredCountToday());
            Livewire::test(RecepcionHoy::class)
                ->assertCanSeeTableRecords([$first, $last])
                ->assertCanNotSeeTableRecords([$next]);
        });
    }

    public function test_busqueda_del_mostrador_por_nombre_documento_o_celular_respeta_la_sede_y_el_dia(): void
    {
        $this->enTransaccion(function (): void {
            $this->travelTo(now()->setDate(2030, 1, 7)->setTime(12, 0));
            $user = $this->usuario('recepcion@sigcm.local');
            $this->actingAs($user);
            $site = Site::query()->orderBy('id')->firstOrFail();
            app(CurrentSite::class)->set($site->id);
            $other = Site::factory()->create();
            $patient = Patient::factory()->create(['first_names' => 'Aurora', 'last_names' => 'Demostracion']);
            $create = fn (int $siteId, Patient $person, int $hours): Appointment => Appointment::factory()->create([
                'site_id' => $siteId,
                'patient_id' => $person->id,
                'starts_at' => today()->addHours($hours),
                'ends_at' => today()->addHours($hours)->addMinutes(20),
            ]);
            $target = $create($site->id, $patient, 8);
            $foreign = $create($other->id, $patient, 9);
            $tomorrow = $create($site->id, $patient, 34);
            $otherPatient = $create($site->id, Patient::factory()->create(['first_names' => 'Segundo', 'last_names' => 'Ejemplo']), 10);
            $page = Livewire::test(RecepcionHoy::class);
            foreach (['aurora demostra', $patient->document_number, $patient->phone] as $term) {
                $page->searchTable($term)
                    ->assertCanSeeTableRecords([$target])
                    ->assertCanNotSeeTableRecords([$foreign, $tomorrow, $otherPatient]);
            }
            $page->searchTable('')->assertCanSeeTableRecords([$target, $otherPatient]);
        });
    }

    public function test_agrupar_por_medico_mantiene_juntas_las_citas_y_prioriza_la_sala_sin_mezclar_apellidos_iguales(): void
    {
        $this->enTransaccion(function (): void {
            $this->travelTo(now()->setDate(2030, 1, 7)->setTime(12, 0));
            $this->actingAs($this->usuario('recepcion@sigcm.local'));
            $site = Site::query()->orderBy('id')->firstOrFail();
            app(CurrentSite::class)->set($site->id);
            $first = Doctor::factory()->create(['first_names' => 'Alba', 'last_names' => 'Prueba']);
            $second = Doctor::factory()->create(['first_names' => 'Bruno', 'last_names' => 'Prueba']);
            $create = fn (Doctor $doctor, int $hour, AppointmentStatus $status): Appointment => Appointment::factory()->create([
                'site_id' => $site->id, 'doctor_id' => $doctor->id, 'status' => $status,
                'starts_at' => today()->addHours($hour),
                'ends_at' => today()->addHours($hour)->addMinutes(20),
            ]);
            $pending = $create($first, 8, AppointmentStatus::Pending);
            $confirmed = $create($second, 9, AppointmentStatus::Confirmed);
            $inRoom = $create($first, 10, AppointmentStatus::CheckedIn);

            Livewire::test(RecepcionHoy::class)
                ->assertCanSeeTableRecords([$inRoom, $pending, $confirmed], inOrder: true)
                ->assertSee($first->full_name)
                ->assertSee($second->full_name)
                ->filterTable('doctor_id', $second->id)
                ->assertCanSeeTableRecords([$confirmed])
                ->assertCanNotSeeTableRecords([$inRoom, $pending])
                ->call('showQueue', AppointmentStatus::CheckedIn->value)
                ->assertSee(__('sigcm.reception_today.show_all'))
                ->assertCanSeeTableRecords([$inRoom])
                ->assertCanNotSeeTableRecords([$confirmed, $pending])
                ->call('showQueue', AppointmentStatus::CheckedIn->value)
                ->assertCanSeeTableRecords([$inRoom, $confirmed, $pending]);
        });
    }

    public function test_acciones_de_fila_respetan_maquina_de_estados_y_confirmacion_masiva(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = $this->usuario('recepcion@sigcm.local');
            $central = Site::query()->orderBy('id')->firstOrFail();
            $recepcion->sites()->sync([$central->id]);

            $doctor = Doctor::query()->orderBy('id')->firstOrFail();
            $doctor->sites()->syncWithoutDetaching([$central->id]);
            $patients = Patient::query()->orderBy('id')->limit(5)->get();

            $this->travelTo(now()->setDate(2030, 1, 7)->setTime(12, 0));
            $localNow = app(ClinicTimezone::class)->now();
            $anchor = $localNow->subMinutes(15);

            $pendingOne = Appointment::factory()->create([
                'patient_id' => $patients[0]->id,
                'doctor_id' => $doctor->id,
                'site_id' => $central->id,
                'starts_at' => $anchor,
                'ends_at' => $anchor->addMinutes(15),
                'status' => AppointmentStatus::Pending,
            ]);

            $pendingBulkOne = Appointment::factory()->create([
                'patient_id' => $patients[1]->id,
                'doctor_id' => $doctor->id,
                'site_id' => $central->id,
                'starts_at' => $anchor->addMinutes(15),
                'ends_at' => $anchor->addMinutes(30),
                'status' => AppointmentStatus::Pending,
            ]);

            $pendingBulkTwo = Appointment::factory()->create([
                'patient_id' => $patients[2]->id,
                'doctor_id' => $doctor->id,
                'site_id' => $central->id,
                'starts_at' => $anchor->addMinutes(30),
                'ends_at' => $anchor->addMinutes(45),
                'status' => AppointmentStatus::Pending,
            ]);

            $pendingNoShow = Appointment::factory()->create([
                'patient_id' => $patients[3]->id,
                'doctor_id' => $doctor->id,
                'site_id' => $central->id,
                'starts_at' => $anchor->addMinutes(45),
                'ends_at' => $anchor->addMinutes(60),
                'status' => AppointmentStatus::Pending,
            ]);

            $expiredToday = Appointment::factory()->create([
                'patient_id' => $patients[4]->id,
                'doctor_id' => $doctor->id,
                'site_id' => $central->id,
                'starts_at' => $localNow->startOfDay()->addMinutes(5),
                'ends_at' => $localNow->startOfDay()->addMinutes(20),
                'status' => AppointmentStatus::Expired,
            ]);

            $this->actingAs($recepcion);
            app(CurrentSite::class)->set($central->id);

            $page = Livewire::test(RecepcionHoy::class)->assertOk();

            $page->callTableAction('confirmar', $pendingOne)
                ->assertHasNoTableActionErrors()
                ->assertNotified(__('sigcm.schedule.confirmed_ok'));
            $this->assertSame(AppointmentStatus::Confirmed, $pendingOne->fresh()?->status);

            $page->callTableAction('llegoEnSala', $pendingOne)
                ->assertHasNoTableActionErrors()
                ->assertNotified(__('sigcm.schedule.checked_in_ok'));
            $this->assertSame(AppointmentStatus::CheckedIn, $pendingOne->fresh()?->status);

            $page->callTableAction('noAsistio', $pendingNoShow)
                ->assertHasNoTableActionErrors()
                ->assertNotified(__('sigcm.schedule.no_show_ok'));
            $this->assertSame(AppointmentStatus::NoShow, $pendingNoShow->fresh()?->status);

            $page->callTableAction('corregirVencida', $expiredToday, data: [
                'status' => AppointmentStatus::NoShow->value,
                'reason' => 'Paciente avisó que no acudirá hoy.',
            ])
                ->assertHasNoTableActionErrors()
                ->assertNotified(__('sigcm.schedule.form.corrected_ok'));
            $this->assertSame(AppointmentStatus::NoShow, $expiredToday->fresh()?->status);
            $this->assertTrue(AuditEvent::query()
                ->where('entity_name', 'appointments')
                ->where('entity_id', $expiredToday->id)
                ->exists());

            $page->callTableBulkAction('confirmarSeleccionadas', [$pendingBulkOne, $pendingBulkTwo])
                ->assertNotified(trans_choice('sigcm.reception_today.bulk_confirmed_ok', 2, ['count' => 2]));

            $this->assertSame(AppointmentStatus::Confirmed, $pendingBulkOne->fresh()?->status);
            $this->assertSame(AppointmentStatus::Confirmed, $pendingBulkTwo->fresh()?->status);
        });
    }
}

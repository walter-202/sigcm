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
use App\Queries\RecepcionHoyQuery;
use App\Support\Sites\ClinicTimezone;
use App\Support\Sites\CurrentSite;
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
            $localNow = app(ClinicTimezone::class)->now();
            $anchor = $localNow->hour < 1 ? $localNow->addMinutes(15) : $localNow->subMinutes(20);

            $todayInRoom = Appointment::factory()->create([
                'patient_id' => $patientWithAllergy->id,
                'doctor_id' => $doctor->id,
                'site_id' => $central->id,
                'starts_at' => $anchor->setTimezone('UTC'),
                'ends_at' => $anchor->addMinutes(20)->setTimezone('UTC'),
                'status' => AppointmentStatus::CheckedIn,
            ]);

            $tomorrowAppointment = Appointment::factory()->create([
                'patient_id' => $otherPatient->id,
                'doctor_id' => $doctor->id,
                'site_id' => $central->id,
                'starts_at' => $localNow->addDays(2)->setTime(10, 0)->setTimezone('UTC'),
                'ends_at' => $localNow->addDays(2)->setTime(10, 30)->setTimezone('UTC'),
                'status' => AppointmentStatus::Confirmed,
            ]);

            $foreignSiteAppointment = $norte instanceof Site
                ? Appointment::factory()->create([
                    'patient_id' => $otherPatient->id,
                    'doctor_id' => $doctor->id,
                    'site_id' => $norte->id,
                    'starts_at' => $anchor->addMinutes(25)->setTimezone('UTC'),
                    'ends_at' => $anchor->addMinutes(45)->setTimezone('UTC'),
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

    public function test_acciones_de_fila_respetan_maquina_de_estados_y_confirmacion_masiva(): void
    {
        $this->enTransaccion(function (): void {
            $recepcion = $this->usuario('recepcion@sigcm.local');
            $central = Site::query()->orderBy('id')->firstOrFail();
            $recepcion->sites()->sync([$central->id]);

            $doctor = Doctor::query()->orderBy('id')->firstOrFail();
            $doctor->sites()->syncWithoutDetaching([$central->id]);
            $patients = Patient::query()->orderBy('id')->limit(5)->get();

            $localNow = app(ClinicTimezone::class)->now();
            $anchor = $localNow->hour < 1 ? $localNow->addMinutes(20) : $localNow->subMinutes(15);

            $pendingOne = Appointment::factory()->create([
                'patient_id' => $patients[0]->id,
                'doctor_id' => $doctor->id,
                'site_id' => $central->id,
                'starts_at' => $anchor->setTimezone('UTC'),
                'ends_at' => $anchor->addMinutes(15)->setTimezone('UTC'),
                'status' => AppointmentStatus::Pending,
            ]);

            $pendingBulkOne = Appointment::factory()->create([
                'patient_id' => $patients[1]->id,
                'doctor_id' => $doctor->id,
                'site_id' => $central->id,
                'starts_at' => $anchor->addMinutes(15)->setTimezone('UTC'),
                'ends_at' => $anchor->addMinutes(30)->setTimezone('UTC'),
                'status' => AppointmentStatus::Pending,
            ]);

            $pendingBulkTwo = Appointment::factory()->create([
                'patient_id' => $patients[2]->id,
                'doctor_id' => $doctor->id,
                'site_id' => $central->id,
                'starts_at' => $anchor->addMinutes(30)->setTimezone('UTC'),
                'ends_at' => $anchor->addMinutes(45)->setTimezone('UTC'),
                'status' => AppointmentStatus::Pending,
            ]);

            $pendingNoShow = Appointment::factory()->create([
                'patient_id' => $patients[3]->id,
                'doctor_id' => $doctor->id,
                'site_id' => $central->id,
                'starts_at' => $anchor->addMinutes(45)->setTimezone('UTC'),
                'ends_at' => $anchor->addMinutes(60)->setTimezone('UTC'),
                'status' => AppointmentStatus::Pending,
            ]);

            $expiredToday = Appointment::factory()->create([
                'patient_id' => $patients[4]->id,
                'doctor_id' => $doctor->id,
                'site_id' => $central->id,
                'starts_at' => $localNow->startOfDay()->addMinutes(5)->setTimezone('UTC'),
                'ends_at' => $localNow->startOfDay()->addMinutes(20)->setTimezone('UTC'),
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

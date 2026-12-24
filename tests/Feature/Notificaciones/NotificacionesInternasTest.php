<?php

declare(strict_types=1);

namespace Tests\Feature\Notificaciones;

use App\Actions\Appointments\CancelarCita;
use App\Actions\Appointments\RegistrarLlegada;
use App\Actions\Appointments\ReprogramarCita;
use App\Actions\Appointments\ReservarCita;
use App\Actions\Clinical\RegistrarResultadoOrden;
use App\Contracts\ClinicalNotifier;
use App\Data\Appointments\ReprogramarCitaData;
use App\Data\Appointments\ReservarCitaData;
use App\Enums\AppointmentStatus;
use App\Enums\ConsultationStatus;
use App\Filament\Resources\Appointments\Pages\CreateAppointment;
use App\Filament\Widgets\AgendaCalendarWidget;
use App\Models\Appointment;
use App\Models\ClinicalOrder;
use App\Models\Doctor;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Models\Site;
use App\Models\User;
use App\Settings\NotificationSettings;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Cobertura integral del issue #29 (RN-02): notificaciones internas en base de datos,
 * polling de 30 s, canales configurables en `NotificationSettings`, acción «Ver»
 * y cero datos clínicos sensibles en el texto de los avisos.
 */
class NotificacionesInternasTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        Filament::setCurrentPanel('admin');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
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
     * @return array{medico: User, doctor: Doctor, recepcion: User, site: Site, patient: Patient}
     */
    private function contextoClinico(): array
    {
        /** @var Site $site */
        $site = Site::query()->orderBy('id')->firstOrFail();

        /** @var User $medico */
        $medico = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
        $medico->forceFill(['is_active' => true])->save();
        $medico->sites()->syncWithoutDetaching([$site->id]);

        /** @var Doctor $doctor */
        $doctor = $medico->doctor ?? Doctor::factory()->create(['user_id' => $medico->id, 'is_active' => true]);
        $doctor->forceFill(['is_active' => true])->save();
        $doctor->sites()->syncWithoutDetaching([$site->id]);

        /** @var User $recepcion */
        $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
        $recepcion->forceFill(['is_active' => true])->save();
        $recepcion->sites()->sync([$site->id]);

        /** @var Patient $patient */
        $patient = Patient::factory()->create(['is_active' => true]);

        return [
            'medico' => $medico,
            'doctor' => $doctor,
            'recepcion' => $recepcion,
            'site' => $site,
            'patient' => $patient,
        ];
    }

    public function test_el_panel_activa_notificaciones_en_base_de_datos_con_polling_de_30s(): void
    {
        $panel = Filament::getPanel('admin');

        $this->assertTrue($panel->hasDatabaseNotifications());
        $this->assertSame('30s', $panel->getDatabaseNotificationsPollingInterval());
    }

    public function test_paciente_en_sala_notifica_al_medico_con_accion_ver_y_sin_datos_clinicos(): void
    {
        $this->enTransaccion(function (): void {
            Carbon::setTestNow(Carbon::parse('2026-12-28 08:30:00', 'America/La_Paz'));

            $ctx = $this->contextoClinico();
            $sensible = 'Sospecha confidencial de VIH y neoplasia';

            $appointment = Appointment::factory()->create([
                'patient_id' => $ctx['patient']->id,
                'doctor_id' => $ctx['doctor']->id,
                'site_id' => $ctx['site']->id,
                'starts_at' => Carbon::parse('2026-12-28 09:00:00', 'America/La_Paz'),
                'ends_at' => Carbon::parse('2026-12-28 09:30:00', 'America/La_Paz'),
                'status' => AppointmentStatus::Confirmed,
                'reason' => $sensible,
            ]);

            $before = $ctx['medico']->notifications()->count();

            app(RegistrarLlegada::class)->handle($appointment, $ctx['recepcion']->id);

            $notifications = $ctx['medico']->notifications()->latest()->get();
            $this->assertCount($before + 1, $notifications);

            /** @var array<string, mixed> $data */
            $data = (array) $notifications->first()->data;
            $this->assertSame('filament', $data['format'] ?? null);
            $this->assertSame(__('sigcm.notifications.patient_checked_in.title'), $data['title'] ?? null);
            $this->assertStringNotContainsString($sensible, (string) ($data['body'] ?? ''));
            $this->assertSame(__('sigcm.notifications.view_action'), $data['actions'][0]['label'] ?? null);
            $this->assertStringContainsString("/admin/appointments/{$appointment->id}", (string) ($data['actions'][0]['url'] ?? ''));
        });
    }

    public function test_cita_de_hoy_o_manana_creada_reprogramada_y_cancelada_notifica_al_medico(): void
    {
        $this->enTransaccion(function (): void {
            // Lunes 08:00 en La Paz: hoy y mañana son días laborables.
            Carbon::setTestNow(Carbon::parse('2026-12-28 08:00:00', 'America/La_Paz'));

            $ctx = $this->contextoClinico();
            $this->actingAs($ctx['recepcion']);

            $before = $ctx['medico']->notifications()->count();

            // 1. Cita para hoy → debe notificar
            $todayAppt = app(ReservarCita::class)->handle(new ReservarCitaData(
                patientId: $ctx['patient']->id,
                doctorId: $ctx['doctor']->id,
                startsAt: '2026-12-28 10:00:00',
                endsAt: '2026-12-28 10:30:00',
                status: AppointmentStatus::Pending,
                reason: 'Motivo confidencial de consulta',
                createdByUserId: $ctx['recepcion']->id,
                siteId: $ctx['site']->id,
            ));

            $this->assertSame($before + 1, $ctx['medico']->notifications()->count());
            $createdData = (array) $ctx['medico']->notifications()->latest()->first()->data;
            $this->assertSame(__('sigcm.notifications.appointment_created.title'), $createdData['title'] ?? null);
            $this->assertStringNotContainsString('Motivo confidencial', (string) ($createdData['body'] ?? ''));

            // 2. Reprogramar a mañana → debe notificar
            Carbon::setTestNow(Carbon::parse('2026-12-28 08:01:00', 'America/La_Paz'));

            app(ReprogramarCita::class)->handle(
                appointment: $todayAppt,
                actorUserId: $ctx['recepcion']->id,
                data: new ReprogramarCitaData(
                    newStart: '2026-12-29 11:00:00',
                    newEnd: '2026-12-29 11:30:00',
                    reason: 'Ajuste de horario del paciente',
                ),
            );

            $this->assertSame($before + 2, $ctx['medico']->notifications()->count());
            $reschedData = (array) $ctx['medico']->notifications()->latest()->first()->data;
            $this->assertSame(__('sigcm.notifications.appointment_rescheduled.title'), $reschedData['title'] ?? null);

            // 3. Cancelar cita de mañana → debe notificar
            Carbon::setTestNow(Carbon::parse('2026-12-28 08:02:00', 'America/La_Paz'));

            app(CancelarCita::class)->handle($todayAppt->refresh(), $ctx['recepcion']->id, 'No puede asistir');

            $this->assertSame($before + 3, $ctx['medico']->notifications()->count());
            $cancelData = (array) $ctx['medico']->notifications()->latest()->first()->data;
            $this->assertSame(__('sigcm.notifications.appointment_cancelled.title'), $cancelData['title'] ?? null);

            // 4. Cita para dentro de 7 días (fuera de ventana hoy/mañana) → NO debe notificar
            app(ReservarCita::class)->handle(new ReservarCitaData(
                patientId: $ctx['patient']->id,
                doctorId: $ctx['doctor']->id,
                startsAt: '2027-01-04 10:00:00',
                endsAt: '2027-01-04 10:30:00',
                status: AppointmentStatus::Pending,
                reason: 'Control lejano',
                createdByUserId: $ctx['recepcion']->id,
                siteId: $ctx['site']->id,
            ));

            $this->assertSame($before + 3, $ctx['medico']->notifications()->count());
        });
    }

    public function test_cita_vencida_notifica_al_medico_y_a_recepcion_de_la_sede(): void
    {
        $this->enTransaccion(function (): void {
            Carbon::setTestNow(Carbon::parse('2026-12-28 14:00:00', 'America/La_Paz'));

            $ctx = $this->contextoClinico();

            $expiredCandidate = Appointment::factory()->create([
                'patient_id' => $ctx['patient']->id,
                'doctor_id' => $ctx['doctor']->id,
                'site_id' => $ctx['site']->id,
                'starts_at' => Carbon::parse('2026-12-28 08:00:00', 'America/La_Paz'),
                'ends_at' => Carbon::parse('2026-12-28 08:30:00', 'America/La_Paz'),
                'status' => AppointmentStatus::Confirmed,
                'reason' => 'Antecedente psiquiátrico sensible',
            ]);

            $medicoBefore = $ctx['medico']->notifications()->count();
            $recepcionBefore = $ctx['recepcion']->notifications()->count();

            Artisan::call('sigcm:cerrar-citas-vencidas');

            $this->assertSame(AppointmentStatus::Expired, $expiredCandidate->refresh()->status);
            $this->assertGreaterThan($medicoBefore, $ctx['medico']->notifications()->count());
            $this->assertGreaterThan($recepcionBefore, $ctx['recepcion']->notifications()->count());

            $medicoLatest = (array) $ctx['medico']->notifications()->latest()->first()->data;
            $this->assertSame(__('sigcm.notifications.appointment_expired.title'), $medicoLatest['title'] ?? null);
            $this->assertStringNotContainsString('psiquiátrico', (string) ($medicoLatest['body'] ?? ''));
            $this->assertSame(__('sigcm.notifications.view_action'), $medicoLatest['actions'][0]['label'] ?? null);
        });
    }

    public function test_borrador_sin_firmar_mas_de_24h_notifica_al_medico_y_deduplica(): void
    {
        $this->enTransaccion(function (): void {
            Carbon::setTestNow(Carbon::parse('2026-12-28 12:00:00', 'America/La_Paz'));

            $ctx = $this->contextoClinico();
            $sensible = 'Diagnóstico confidencial de depresión mayor';

            $draft = MedicalConsultation::factory()->create([
                'patient_id' => $ctx['patient']->id,
                'doctor_id' => $ctx['doctor']->id,
                'status' => ConsultationStatus::Draft,
                'occurred_at' => Carbon::parse('2026-12-26 10:00:00', 'America/La_Paz'),
                'chief_complaint' => $sensible,
            ]);

            $before = $ctx['medico']->notifications()->count();

            Artisan::call('sigcm:notificar-borradores-sin-firmar');
            $afterFirst = $ctx['medico']->notifications()->count();

            $this->assertGreaterThan($before, $afterFirst);

            $latest = (array) $ctx['medico']->notifications()->latest()->first()->data;
            $this->assertSame(__('sigcm.notifications.unsigned_draft_24h.title'), $latest['title'] ?? null);
            $this->assertStringNotContainsString($sensible, (string) ($latest['body'] ?? ''));
            $this->assertStringContainsString("/admin/medical-consultations/{$draft->id}/edit", (string) ($latest['actions'][0]['url'] ?? ''));

            // Segunda corrida dentro de las mismas 24 h no debe duplicar la notificación.
            Artisan::call('sigcm:notificar-borradores-sin-firmar');
            $this->assertSame($afterFirst, $ctx['medico']->notifications()->count());
        });
    }

    public function test_informe_diagnostico_registrado_notifica_al_medico_sin_resultados_sensibles(): void
    {
        $this->enTransaccion(function (): void {
            $ctx = $this->contextoClinico();

            $consultation = MedicalConsultation::factory()->create([
                'patient_id' => $ctx['patient']->id,
                'doctor_id' => $ctx['doctor']->id,
                'status' => ConsultationStatus::Signed,
                'occurred_at' => now()->subHours(2),
                'signed_at' => now()->subHour(),
            ]);

            $order = ClinicalOrder::factory()->create([
                'consultation_id' => $consultation->id,
                'title' => 'Hemograma completo',
            ]);

            $before = $ctx['medico']->notifications()->count();
            $sensible = 'Leucocitosis severa compatible con leucemia aguda';

            app(RegistrarResultadoOrden::class)->handle(
                order: $order,
                interpretation: $sensible,
                items: [[
                    'test_code' => 'WBC',
                    'test_name' => 'Leucocitos',
                    'value_kind' => 'number',
                    'result_number' => 45000,
                    'unit_code' => '/uL',
                    'reference_range' => '4500-11000',
                ]],
            );

            $this->assertSame($before + 1, $ctx['medico']->notifications()->count());

            $latest = (array) $ctx['medico']->notifications()->latest()->first()->data;
            $this->assertSame(__('sigcm.notifications.diagnostic_report_registered.title'), $latest['title'] ?? null);
            $this->assertStringNotContainsString($sensible, (string) ($latest['body'] ?? ''));
            $this->assertStringNotContainsString('45000', (string) ($latest['body'] ?? ''));
            $this->assertSame(__('sigcm.notifications.view_action'), $latest['actions'][0]['label'] ?? null);
            $this->assertStringContainsString("/admin/medical-consultations/{$consultation->id}", (string) ($latest['actions'][0]['url'] ?? ''));
        });
    }

    public function test_respeta_interruptores_de_notification_settings(): void
    {
        $this->enTransaccion(function (): void {
            Carbon::setTestNow(Carbon::parse('2026-12-28 08:30:00', 'America/La_Paz'));

            $ctx = $this->contextoClinico();

            $settings = app(NotificationSettings::class);
            $settings->notify_patient_checked_in = false;
            $settings->save();

            $appointment = Appointment::factory()->create([
                'patient_id' => $ctx['patient']->id,
                'doctor_id' => $ctx['doctor']->id,
                'site_id' => $ctx['site']->id,
                'starts_at' => Carbon::parse('2026-12-28 09:00:00', 'America/La_Paz'),
                'ends_at' => Carbon::parse('2026-12-28 09:30:00', 'America/La_Paz'),
                'status' => AppointmentStatus::Confirmed,
            ]);

            $before = $ctx['medico']->notifications()->count();

            app(RegistrarLlegada::class)->handle($appointment, $ctx['recepcion']->id);

            $this->assertSame($before, $ctx['medico']->notifications()->count());
        });
    }

    /** @return array<string, mixed> */
    private function datosDeCita(Patient $patient, Doctor $doctor): array
    {
        return [
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'starts_at' => '2026-12-28 10:00:00',
            'ends_at' => '2026-12-28 10:30:00',
            'reason' => 'Cita de prueba',
            'status' => AppointmentStatus::Pending->value,
        ];
    }

    public function test_nueva_cita_desde_el_formulario_avisa_una_vez_al_medico(): void
    {
        $this->enTransaccion(function (): void {
            $this->travelTo('2026-12-28 08:00:00');
            $ctx = $this->contextoClinico();
            $this->actingAs($ctx['recepcion']);
            $before = $ctx['medico']->notifications()->count();

            Livewire::test(CreateAppointment::class)
                ->fillForm($this->datosDeCita($ctx['patient'], $ctx['doctor']))
                ->call('create')
                ->assertHasNoFormErrors();

            $this->assertSame(1, Appointment::where('patient_id', $ctx['patient']->id)->count());
            $this->assertSame($before + 1, $ctx['medico']->notifications()->count());
        });
    }

    public function test_el_calendario_confirma_la_cita_guardada_aunque_falle_el_aviso(): void
    {
        $this->enTransaccion(function (): void {
            $this->travelTo('2026-12-28 08:00:00');
            $ctx = $this->contextoClinico();
            $this->actingAs($ctx['recepcion']);
            $this->mock(ClinicalNotifier::class)->shouldReceive('appointmentCreated')
                ->once()->andThrow(new RuntimeException('Fallo de prueba'));

            Livewire::test(AgendaCalendarWidget::class)
                ->callAction('createAppointment', data: $this->datosDeCita($ctx['patient'], $ctx['doctor']))
                ->assertNotified(__('sigcm.schedule.created_ok'))
                ->assertNotNotified(__('sigcm.schedule.create_error'));

            $this->assertSame(1, Appointment::where('patient_id', $ctx['patient']->id)->count());
        });
    }

    public function test_dos_ejecuciones_con_cola_retrasada_entregan_un_solo_recordatorio(): void
    {
        $this->enTransaccion(function (): void {
            $this->travelTo('2026-12-28 08:00:00');
            $ctx = $this->contextoClinico();
            $draft = MedicalConsultation::factory()->create([
                'patient_id' => $ctx['patient']->id,
                'doctor_id' => $ctx['doctor']->id,
                'status' => ConsultationStatus::Draft,
                'occurred_at' => now()->subHours(28),
            ]);

            $queue = 'test-borrador-'.$draft->id;
            config(['queue.default' => 'database', 'queue.connections.database.queue' => $queue]);
            $notifier = app(ClinicalNotifier::class);
            $notifier->unsignedDraftOverdue($draft);
            $this->travel(1)->hour();
            $notifier->unsignedDraftOverdue($draft);

            $worker = app('queue')->connection('database');
            $this->assertSame(2, $worker->size($queue));
            $before = $ctx['medico']->notifications()->count();
            for ($i = 0; $i < 2; $i++) {
                $job = $worker->pop($queue);
                $this->assertNotNull($job);
                $job->fire();
                $job->delete();
            }
            $this->assertSame($before + 1, $ctx['medico']->notifications()->count());

            $this->travel(24)->hours();
            $notifier->unsignedDraftOverdue($draft);
            $this->assertSame(1, $worker->size($queue));
        });
    }
}

<?php

namespace Tests\Feature\Agenda;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AuditEvent;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Agenda\Concerns\CleansClinicSchedule;
use Tests\TestCase;

class CitasVencidasTest extends TestCase
{
    use CleansClinicSchedule;

    private User $recepcion;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');

        $this->resetClinicSchedule();

        $this->recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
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
        }
    }

    public function test_comando_cierra_citas_vencidas_segun_tolerancia(): void
    {
        $this->inRollback(function (): void {
            Carbon::setTestNow(Carbon::parse('2026-12-02 12:30:00', 'America/La_Paz'));
            config(['sigcm.appointments.expiry_grace_minutes' => 120]);

            // ends_at 09:30 + 120 min = 11:30: ya venció.
            $expired = Appointment::factory()->create([
                'patient_id' => Patient::factory(),
                'doctor_id' => Doctor::factory(),
                'starts_at' => '2026-12-02 09:00:00-04',
                'ends_at' => '2026-12-02 09:30:00-04',
                'status' => AppointmentStatus::CheckedIn,
                'reason' => 'Cita vencida de ayer',
            ]);

            // ends_at 11:15 + 120 min = 13:15: todavía dentro de tolerancia.
            $inTolerance = Appointment::factory()->create([
                'patient_id' => Patient::factory(),
                'doctor_id' => Doctor::factory(),
                'starts_at' => '2026-12-02 11:15:00-04',
                'ends_at' => '2026-12-02 11:45:00-04',
                'status' => AppointmentStatus::Pending,
                'reason' => 'Cita dentro de tolerancia',
            ]);

            $this->artisan('sigcm:cerrar-citas-vencidas')->assertSuccessful();

            $this->assertSame(AppointmentStatus::Expired, $expired->fresh()?->status);
            $this->assertSame(AppointmentStatus::Pending, $inTolerance->fresh()?->status);
        });
    }

    public function test_cita_vencida_queda_registrada_en_audit_events(): void
    {
        $this->inRollback(function (): void {
            Carbon::setTestNow(Carbon::parse('2026-12-02 18:00:00', 'America/La_Paz'));

            $appointment = Appointment::factory()->create([
                'patient_id' => Patient::factory(),
                'doctor_id' => Doctor::factory(),
                'starts_at' => '2026-12-01 10:00:00-04',
                'ends_at' => '2026-12-01 10:30:00-04',
                'status' => AppointmentStatus::Confirmed,
                'reason' => 'Cita sin cerrar de ayer',
            ]);

            $this->artisan('sigcm:cerrar-citas-vencidas')->assertSuccessful();

            $this->assertSame(AppointmentStatus::Expired, $appointment->fresh()?->status);

            $audit = AuditEvent::query()
                ->where('entity_name', 'appointments')
                ->where('entity_id', $appointment->id)
                ->where('operation', 'UPDATE')
                ->get()
                ->first(fn (AuditEvent $event): bool => ($event->changed_fields['new_status'] ?? null) === 'expired');

            $this->assertNotNull($audit, 'El cambio a vencida debe quedar en audit_events.');
            $this->assertSame('confirmed', $audit->changed_fields['previous_status']);
        });
    }

    public function test_dry_run_no_modifica_citas(): void
    {
        $this->inRollback(function (): void {
            Carbon::setTestNow(Carbon::parse('2026-12-02 18:00:00', 'America/La_Paz'));

            $appointment = Appointment::factory()->create([
                'patient_id' => Patient::factory(),
                'doctor_id' => Doctor::factory(),
                'starts_at' => '2026-12-01 11:00:00-04',
                'ends_at' => '2026-12-01 11:30:00-04',
                'status' => AppointmentStatus::Confirmed,
            ]);

            $this->artisan('sigcm:cerrar-citas-vencidas', ['--dry-run' => true])->assertSuccessful();

            $this->assertSame(AppointmentStatus::Confirmed, $appointment->fresh()?->status);
        });
    }

    public function test_el_vencimiento_automatico_se_audita_como_sistema(): void
    {
        $this->inRollback(function (): void {
            Carbon::setTestNow(Carbon::parse('2026-12-02 18:00:00', 'America/La_Paz'));

            // La cita la creó recepción, pero el vencimiento lo hace el sistema.
            $appointment = Appointment::factory()->create([
                'patient_id' => Patient::factory(),
                'doctor_id' => Doctor::factory(),
                'created_by_user_id' => $this->recepcion->id,
                'starts_at' => '2026-12-01 10:00:00-04',
                'ends_at' => '2026-12-01 10:30:00-04',
                'status' => AppointmentStatus::Confirmed,
            ]);

            $this->artisan('sigcm:cerrar-citas-vencidas')->assertSuccessful();

            $this->assertSame(AppointmentStatus::Expired, $appointment->fresh()?->status);

            $audit = AuditEvent::query()
                ->where('entity_name', 'appointments')
                ->where('entity_id', $appointment->id)
                ->where('operation', 'UPDATE')
                ->get()
                ->first(fn (AuditEvent $event): bool => ($event->changed_fields['new_status'] ?? null) === 'expired');

            $this->assertNotNull($audit);
            $this->assertNull($audit->actor_user_id, 'El vencimiento no debe atribuirse al creador de la cita.');
        });
    }

    public function test_la_cita_vencida_no_cuenta_como_activa_en_la_agenda(): void
    {
        $this->inRollback(function (): void {
            $active = Appointment::factory()->create([
                'patient_id' => Patient::factory(),
                'doctor_id' => Doctor::factory(),
                'starts_at' => '2026-12-03 09:00:00-04',
                'ends_at' => '2026-12-03 09:30:00-04',
                'status' => AppointmentStatus::Expired,
            ]);

            $this->assertFalse($active->status->isActive());
            $this->assertTrue($active->status->isTerminal());
            $this->assertSame('Vencida', $active->status->getLabel());
        });
    }

    public function test_la_atencion_rechaza_citas_pasadas_fuera_de_tolerancia(): void
    {
        $this->inRollback(function (): void {
            Carbon::setTestNow(Carbon::parse('2026-12-02 18:00:00', 'America/La_Paz'));

            $old = Appointment::factory()->create([
                'patient_id' => Patient::factory(),
                'doctor_id' => Doctor::factory(),
                'starts_at' => '2026-12-01 09:00:00-04',
                'ends_at' => '2026-12-01 09:30:00-04',
                'status' => AppointmentStatus::Confirmed,
            ]);

            $this->assertTrue($old->isPastTolerance());
            $this->assertFalse($old->fresh()->isExpired());

            $recent = Appointment::factory()->create([
                'patient_id' => Patient::factory(),
                'doctor_id' => Doctor::factory(),
                'starts_at' => '2026-12-02 17:00:00-04',
                'ends_at' => '2026-12-02 17:30:00-04',
                'status' => AppointmentStatus::Confirmed,
            ]);

            $this->assertFalse($recent->isPastTolerance());
        });
    }
}

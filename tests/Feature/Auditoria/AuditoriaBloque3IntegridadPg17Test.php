<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Actions\Clinical\FirmarConsulta;
use App\Actions\Clinical\ProgramarCitaDeControl;
use App\Actions\Clinical\RegistrarYFirmarConsulta;
use App\Actions\Clinical\SustituirReceta;
use App\Enums\AppointmentStatus;
use App\Enums\ConsultationStatus;
use App\Exceptions\Domain\DomainException;
use App\Models\Appointment;
use App\Models\AuditEvent;
use App\Models\CashSession;
use App\Models\Doctor;
use App\Models\FollowUpPlan;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Models\Service;
use App\Models\ServicePrice;
use App\Models\Site;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Money;

/**
 * Regresiones del Bloque 3 de la auditoría integral (#111):
 * integridad en PostgreSQL 17, SPs, FKs RESTRICT, triggers y acciones clínicas.
 */
class AuditoriaBloque3IntegridadPg17Test extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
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

    public function test_paciente_historico_con_pas_fue_normalizado_a_pasaporte_y_permite_update(): void
    {
        $this->enTransaccion(function (): void {
            $pasCount = Patient::query()->where('document_type', 'PAS')->count();
            $this->assertSame(0, $pasCount);

            $patient = Patient::query()->where('document_number', 'BO847291')->firstOrFail();
            $this->assertSame('PASAPORTE', $patient->document_type);

            $patient->forceFill(['email' => 'camila.actualizada@sigcm.local'])->save();
            $this->assertSame('camila.actualizada@sigcm.local', $patient->refresh()->email);
        });
    }

    public function test_sp_clinicos_rechazan_citas_vencidas_y_actions_traducen_errores(): void
    {
        $this->enTransaccion(function (): void {
            $medicoUser = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
            /** @var Doctor $doctor */
            $doctor = Doctor::query()->where('user_id', $medicoUser->id)->firstOrFail();
            $patient = Patient::factory()->create();
            $site = Site::query()->orderBy('id')->firstOrFail();

            $expired = Appointment::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'site_id' => $site->id,
                'starts_at' => Carbon::now('America/La_Paz')->subDays(2)->setTime(9, 0),
                'ends_at' => Carbon::now('America/La_Paz')->subDays(2)->setTime(9, 30),
                'status' => AppointmentStatus::Expired,
            ]);

            $this->expectException(DomainException::class);

            app(RegistrarYFirmarConsulta::class)->handle([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'appointment_id' => $expired->id,
                'chief_complaint' => 'Control sobre cita vencida',
            ], $medicoUser->id);
        });
    }

    public function test_sp_reprogramar_rechaza_cita_vencida_y_sustituir_receta_inexistente_traduce_error(): void
    {
        $this->enTransaccion(function (): void {
            $medicoUser = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
            /** @var Doctor $doctor */
            $doctor = Doctor::query()->where('user_id', $medicoUser->id)->firstOrFail();
            $patient = Patient::factory()->create();
            $site = Site::query()->orderBy('id')->firstOrFail();

            $expired = Appointment::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'site_id' => $site->id,
                'starts_at' => Carbon::now('America/La_Paz')->subDays(2)->setTime(10, 0),
                'ends_at' => Carbon::now('America/La_Paz')->subDays(2)->setTime(10, 30),
                'status' => AppointmentStatus::Expired,
            ]);

            $caughtReschedule = null;
            try {
                DB::statement('CALL sp_reprogramar_cita_segura(?, ?, ?, ?, ?)', [
                    $expired->id,
                    $medicoUser->id,
                    Carbon::now('America/La_Paz')->addDays(2)->setTime(10, 0)->toDateTimeString(),
                    Carbon::now('America/La_Paz')->addDays(2)->setTime(10, 30)->toDateTimeString(),
                    'Intento sobre cita vencida',
                ]);
            } catch (QueryException $exception) {
                $caughtReschedule = $exception->getMessage();
            }

            $this->assertNotNull($caughtReschedule);
            $this->assertStringContainsString('expired', $caughtReschedule);

            $this->expectException(DomainException::class);
            app(SustituirReceta::class)->handle(99999999, $medicoUser->id, 'No existe');
        });
    }

    public function test_firmar_consulta_usa_transaccion_y_traduce_errores_postgres(): void
    {
        $this->enTransaccion(function (): void {
            $medicoUser = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
            /** @var Doctor $doctor */
            $doctor = Doctor::query()->where('user_id', $medicoUser->id)->firstOrFail();
            $patient = Patient::factory()->create();

            $consultation = MedicalConsultation::factory()->create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'status' => ConsultationStatus::Draft,
                'chief_complaint' => 'Control postoperatorio',
            ]);
            $consultation->diagnoses()->create([
                'code_system' => 'CIE-10',
                'code' => 'Z09',
                'diagnosis_text' => 'Seguimiento médico',
                'certainty' => 'confirmed',
                'is_primary' => true,
                'created_at' => now(),
            ]);

            $this->expectException(DomainException::class);
            app(FirmarConsulta::class)->handle($consultation, $medicoUser->id, 'Control', 99999999);
        });
    }

    public function test_fks_restrict_y_triggers_de_auditoria_estan_activos_en_tablas_nuevas(): void
    {
        $this->enTransaccion(function (): void {
            $expectedConstraints = [
                'fk_service_prices_site_id',
                'fk_cash_sessions_site_id',
                'fk_receipt_sequences_site_id',
                'fk_cobros_payments_registered_by',
                'fk_cobros_payments_verified_by',
                'cobros_charges_created_by_foreign',
                'cash_sessions_closed_by_foreign',
            ];

            foreach ($expectedConstraints as $constraint) {
                $row = DB::selectOne(
                    "SELECT confdeltype FROM pg_constraint WHERE conname = ? AND contype = 'f'",
                    [$constraint],
                );
                $this->assertNotNull($row, "Falta la FK {$constraint}.");
                $this->assertSame('r', $row->confdeltype, "La FK {$constraint} debe ser RESTRICT.");
            }

            $user = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
            $site = Site::query()->create([
                'name' => 'Sede Auditoría',
                'code' => 'AUD99',
                'timezone' => 'America/La_Paz',
                'is_active' => true,
            ]);

            $service = Service::factory()->create(['name' => 'Servicio Auditoría']);
            ServicePrice::factory()->for($service)->price('110.00')->create(['site_id' => $site->id]);

            $session = CashSession::factory()->create([
                'user_id' => $user->id,
                'site_id' => $site->id,
            ]);

            $charge = Charge::query()->create([
                'site_id' => $site->id,
                'service_id' => $service->id,
                'status' => ChargeState::Open,
                'amount_cents' => 11000,
                'currency' => 'BOB',
                'concept' => 'Servicio Auditoría',
                'created_by' => $user->id,
            ]);

            $charge->recordPayment(Money::ofDecimal('110.00'), PaymentMethod::Cash);

            foreach (['sites', 'services', 'service_prices', 'cash_sessions', 'cobros_charges', 'cobros_payments'] as $table) {
                $exists = AuditEvent::query()->where('entity_name', $table)->exists();
                $this->assertTrue($exists, "Se esperaba evento de auditoría para la tabla {$table}.");
            }
        });
    }

    public function test_programar_cita_de_control_delega_en_reservar_cita(): void
    {
        $this->enTransaccion(function (): void {
            $medicoUser = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
            /** @var Doctor $doctor */
            $doctor = Doctor::query()->where('user_id', $medicoUser->id)->firstOrFail();
            $consultation = MedicalConsultation::query()->where('status', 'signed')->orderBy('id')->firstOrFail();

            $followUp = FollowUpPlan::query()->create([
                'originating_consultation_id' => $consultation->id,
                'due_at' => Carbon::now('America/La_Paz')->addDays(7)->setTime(10, 0),
                'goal' => 'Control de presión arterial',
                'status' => 'pending',
            ]);

            $this->actingAs($medicoUser);

            // Al delegar en ReservarCita, rechaza fechas en el pasado igual que el alta normal.
            $this->expectException(InvalidArgumentException::class);

            app(ProgramarCitaDeControl::class)->handle(
                plan: $followUp,
                patientId: (int) $consultation->patient_id,
                doctorId: $doctor->id,
                actorUserId: $medicoUser->id,
                startsAt: Carbon::now('America/La_Paz')->subDays(2)->setTime(10, 0),
                endsAt: Carbon::now('America/La_Paz')->subDays(2)->setTime(10, 30),
            );
        });
    }
}

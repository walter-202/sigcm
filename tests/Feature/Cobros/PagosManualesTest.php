<?php

declare(strict_types=1);

namespace Tests\Feature\Cobros;

use App\Actions\Cobros\AbrirCaja;
use App\Actions\Cobros\AnularCobroDeCita;
use App\Actions\Cobros\RegistrarPagoManual;
use App\Actions\Cobros\SincronizarCobroDeCita;
use App\Actions\Cobros\VerificarPago;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Service;
use App\Models\ServicePrice;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Models\Payment;
use Walter\Cobros\Money;

/**
 * Pagos manuales con comprobante y verificación (#39, FIN-03).
 */
class PagosManualesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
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

    private function cobro(string $price = '150.00'): Charge
    {
        $patient = Patient::query()->orderBy('id')->firstOrFail();
        $doctor = Doctor::query()->orderBy('id')->firstOrFail();
        $site = Site::query()->orderBy('id')->firstOrFail();
        $service = Service::factory()->create();

        ServicePrice::factory()->for($service)->price($price)->create(['site_id' => $site->id]);

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'site_id' => $site->id,
            'service_id' => $service->id,
            'status' => AppointmentStatus::Pending,
        ]);

        return app(SincronizarCobroDeCita::class)->execute($appointment);
    }

    private function cajero(): User
    {
        return User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
    }

    public function test_el_efectivo_exige_caja_abierta(): void
    {
        $this->enTransaccion(function (): void {
            $this->actingAs($this->cajero());

            $this->expectException(InvalidArgumentException::class);

            app(RegistrarPagoManual::class)->execute(
                charge: $this->cobro(),
                amount: Money::ofDecimal('150.00'),
                method: PaymentMethod::Cash,
            );
        });
    }

    public function test_el_efectivo_con_caja_abierta_completa_el_cobro(): void
    {
        $this->enTransaccion(function (): void {
            $user = $this->cajero();
            $this->actingAs($user);

            $charge = $this->cobro();
            $session = app(AbrirCaja::class)->execute((int) $user->id, (int) $charge->getAttribute('site_id'));

            $payment = app(RegistrarPagoManual::class)->execute(
                charge: $charge,
                amount: Money::ofDecimal('150.00'),
                method: PaymentMethod::Cash,
            );

            $this->assertSame(PaymentStatus::Completed, $payment->status);
            $this->assertSame($session->id, (int) $payment->getAttribute('cash_session_id'));
            $this->assertSame(ChargeState::Paid, $charge->refresh()->status);
        });
    }

    public function test_una_transferencia_con_comprobante_queda_pendiente_de_verificar(): void
    {
        $this->enTransaccion(function (): void {
            $this->actingAs($this->cajero());

            $charge = $this->cobro();

            $payment = app(RegistrarPagoManual::class)->execute(
                charge: $charge,
                amount: Money::ofDecimal('150.00'),
                method: PaymentMethod::Transfer,
                reference: 'TRF-001',
                receiptPath: 'comprobantes/trf-001.pdf',
            );

            $this->assertSame(PaymentStatus::PendingVerification, $payment->status);
            // El cobro sigue abierto: un pago informado no cierra nada.
            $this->assertSame(ChargeState::Open, $charge->refresh()->status);
        });
    }

    public function test_verificar_el_pago_marca_el_cobro_pagado(): void
    {
        $this->enTransaccion(function (): void {
            $user = $this->cajero();
            $this->actingAs($user);

            $charge = $this->cobro();
            $payment = app(RegistrarPagoManual::class)->execute(
                charge: $charge,
                amount: Money::ofDecimal('150.00'),
                method: PaymentMethod::Transfer,
                reference: 'TRF-002',
                receiptPath: 'comprobantes/trf-002.pdf',
            );

            app(VerificarPago::class)->approve($payment->refresh(), (int) $user->id);

            $this->assertSame(PaymentStatus::Completed, $payment->refresh()->status);
            $this->assertSame((int) $user->id, (int) $payment->getAttribute('verified_by'));
            $this->assertSame(ChargeState::Paid, $charge->refresh()->status);
        });
    }

    public function test_un_pago_parcial_deja_el_cobro_abierto(): void
    {
        $this->enTransaccion(function (): void {
            $user = $this->cajero();
            $this->actingAs($user);

            $charge = $this->cobro('150.00');

            $payment = app(RegistrarPagoManual::class)->execute(
                charge: $charge,
                amount: Money::ofDecimal('50.00'),
                method: PaymentMethod::Transfer,
                reference: 'TRF-003',
                receiptPath: 'comprobantes/trf-003.pdf',
            );

            // Pendiente de verificar: todavía no suma nada.
            $this->assertSame(ChargeState::Open, $charge->refresh()->status);
            $this->assertTrue($charge->balance()->equals(Money::ofDecimal('150.00')));

            app(VerificarPago::class)->approve($payment, (int) $user->id);

            // Al verificarlo sí descuenta del saldo, pero no cierra el cobro.
            $this->assertSame(ChargeState::Open, $charge->refresh()->status);
            $this->assertTrue($charge->balance()->equals(Money::ofDecimal('100.00')));
        });
    }

    public function test_rechazar_exige_motivo(): void
    {
        $this->enTransaccion(function (): void {
            $this->actingAs($this->cajero());

            $payment = app(RegistrarPagoManual::class)->execute(
                charge: $this->cobro(),
                amount: Money::ofDecimal('150.00'),
                method: PaymentMethod::Transfer,
                reference: 'TRF-004',
                receiptPath: 'comprobantes/trf-004.pdf',
            );

            $this->expectException(InvalidArgumentException::class);

            app(VerificarPago::class)->reject($payment, '   ');
        });
    }

    public function test_rechazar_deja_motivo_y_no_marca_pagado(): void
    {
        $this->enTransaccion(function (): void {
            $user = $this->cajero();
            $this->actingAs($user);

            $charge = $this->cobro();
            $payment = app(RegistrarPagoManual::class)->execute(
                charge: $charge,
                amount: Money::ofDecimal('150.00'),
                method: PaymentMethod::Transfer,
                reference: 'TRF-005',
                receiptPath: 'comprobantes/trf-005.pdf',
            );

            app(VerificarPago::class)->reject($payment, 'Comprobante ilegible', (int) $user->id);

            $this->assertSame(PaymentStatus::Rejected, $payment->refresh()->status);
            $this->assertSame('Comprobante ilegible', $payment->getAttribute('rejection_reason'));
            $this->assertSame(ChargeState::Open, $charge->refresh()->status);
        });
    }

    public function test_la_referencia_es_unica_por_sede_para_no_efectivo(): void
    {
        $this->enTransaccion(function (): void {
            $this->actingAs($this->cajero());

            app(RegistrarPagoManual::class)->execute(
                charge: $this->cobro(),
                amount: Money::ofDecimal('150.00'),
                method: PaymentMethod::Transfer,
                reference: 'TRF-DUP',
                receiptPath: 'comprobantes/a.pdf',
            );

            $threw = false;

            try {
                DB::transaction(fn () => app(RegistrarPagoManual::class)->execute(
                    charge: $this->cobro(),
                    amount: Money::ofDecimal('150.00'),
                    method: PaymentMethod::Transfer,
                    reference: 'TRF-DUP',
                    receiptPath: 'comprobantes/b.pdf',
                ));
            } catch (InvalidArgumentException $exception) {
                // La acción detecta el duplicado antes del insert y da un
                // mensaje de negocio (nunca un 500).
                $threw = str_contains($exception->getMessage(), __('caja.errors.duplicate_reference'));
            }

            $this->assertTrue($threw, 'La referencia duplicada debe rechazarse con mensaje de negocio.');
        });
    }

    public function test_un_importe_cero_o_negativo_se_rechaza(): void
    {
        $this->enTransaccion(function (): void {
            $user = $this->cajero();
            $this->actingAs($user);

            $charge = $this->cobro('100.00');
            app(AbrirCaja::class)->execute((int) $user->id, (int) $charge->getAttribute('site_id'));

            foreach (['0.00', '-50.00'] as $amount) {
                try {
                    app(RegistrarPagoManual::class)->execute(
                        charge: $charge,
                        amount: Money::ofDecimal($amount),
                        method: PaymentMethod::Cash,
                    );
                    $this->fail("El importe {$amount} debió rechazarse.");
                } catch (InvalidArgumentException) {
                    // Esperado.
                }
            }

            $this->assertSame(0, Payment::query()->count());
        });
    }

    public function test_una_transferencia_sin_comprobante_no_se_autoaprueba(): void
    {
        $this->enTransaccion(function (): void {
            $this->actingAs($this->cajero());

            $charge = $this->cobro('100.00');

            $this->expectException(InvalidArgumentException::class);

            app(RegistrarPagoManual::class)->execute(
                charge: $charge,
                amount: Money::ofDecimal('100.00'),
                method: PaymentMethod::Transfer,
                reference: 'TRF-SIN-ADJUNTO',
            );
        });
    }

    public function test_no_se_puede_verificar_un_pago_sobre_un_cobro_anulado(): void
    {
        $this->enTransaccion(function (): void {
            $user = $this->cajero();
            $this->actingAs($user);

            $charge = $this->cobro('100.00');

            $payment = app(RegistrarPagoManual::class)->execute(
                charge: $charge,
                amount: Money::ofDecimal('100.00'),
                method: PaymentMethod::Transfer,
                reference: 'TRF-ANULADO',
                receiptPath: 'comprobantes/x.pdf',
            );

            app(AnularCobroDeCita::class);
            $charge->forceFill([
                'status' => ChargeState::Voided,
                'voided_at' => now(),
                'void_reason' => 'Cita cancelada',
            ])->save();

            try {
                app(VerificarPago::class)->approve($payment->refresh(), (int) $user->id);
                $this->fail('No se debe verificar un pago de un cobro anulado.');
            } catch (InvalidArgumentException) {
                // Esperado.
            }

            $this->assertSame(PaymentStatus::RequiresReview, $payment->refresh()->status);
            $this->assertSame(ChargeState::Voided, $charge->refresh()->status);
            $this->assertNull($charge->paid_at);
        });
    }

    public function test_un_pago_duplicado_no_se_aplica_dos_veces(): void
    {
        $this->enTransaccion(function (): void {
            $user = $this->cajero();
            $this->actingAs($user);

            $charge = $this->cobro('100.00');

            $payment = app(RegistrarPagoManual::class)->execute(
                charge: $charge,
                amount: Money::ofDecimal('100.00'),
                method: PaymentMethod::Transfer,
                reference: 'TRF-DOBLE',
                receiptPath: 'comprobantes/y.pdf',
            );

            app(VerificarPago::class)->approve($payment->refresh(), (int) $user->id);

            try {
                // Segundo verificador con el objeto viejo en memoria.
                app(VerificarPago::class)->approve($payment, (int) $user->id);
                $this->fail('La segunda verificación debió fallar.');
            } catch (InvalidArgumentException) {
                // Esperado.
            }

            $this->assertSame(10000, (int) $charge->refresh()->getAttribute('paid_amount_cents'));
        });
    }

    public function test_un_metodo_que_no_es_efectivo_exige_referencia(): void
    {
        $this->enTransaccion(function (): void {
            $this->actingAs($this->cajero());

            $this->expectException(InvalidArgumentException::class);

            app(RegistrarPagoManual::class)->execute(
                charge: $this->cobro(),
                amount: Money::ofDecimal('150.00'),
                method: PaymentMethod::Card,
            );
        });
    }
}

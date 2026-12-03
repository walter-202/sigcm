<?php

declare(strict_types=1);

namespace Walter\Cobros\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Walter\Cobros\Data\ChargeStatusResult;
use Walter\Cobros\Data\RemoteStatus;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Enums\ChargeStatus;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Events\ReopenedAfterLocalReject;
use Walter\Cobros\Exceptions\ChargeNotPayable;
use Walter\Cobros\Exceptions\ReconsultNeedsReview;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Models\Payment;
use Walter\Cobros\Money;
use Walter\Cobros\Support\ChargeFlow;
use Walter\Cobros\Support\FakeGateway;
use Walter\Cobros\Support\GatewayThrottle;
use Walter\Cobros\Tests\TestCase;

/**
 * Regresiones de QA de la ronda 2 del core.
 */
final class CoreRegressionsTest extends TestCase
{
    use RefreshDatabase;

    private function charge(string $amount = '100.00'): Charge
    {
        return Charge::query()->create([
            'status' => ChargeState::Open,
            'amount_cents' => Money::ofDecimal($amount)->cents,
            'currency' => 'BOB',
            'concept' => 'Consulta',
            'site_id' => 1,
        ]);
    }

    public function test_charge_y_payment_se_serializan_sin_error(): void
    {
        $charge = $this->charge();
        $payment = $charge->recordPayment(Money::ofDecimal('100.00'));

        $chargeArray = $charge->refresh()->toArray();
        $paymentArray = $payment->refresh()->toArray();

        $this->assertIsArray($chargeArray);
        $this->assertArrayHasKey('id', $chargeArray);
        $this->assertIsArray($paymentArray);
        $this->assertArrayHasKey('id', $paymentArray);

        $this->assertIsString($charge->toJson());
        $this->assertIsString($payment->toJson());
    }

    public function test_las_relaciones_usan_los_modelos_configurados(): void
    {
        $charge = $this->charge();
        $charge->recordPayment(Money::ofDecimal('10.00'));

        $this->assertInstanceOf(Payment::class, $charge->payments()->first());
        $this->assertInstanceOf(Charge::class, $charge->payments()->first()->charge);
    }

    public function test_paid_at_solo_se_marca_cuando_el_cobro_queda_saldado(): void
    {
        $charge = $this->charge('100.00');

        $charge->applyPaidAmount(Money::ofDecimal('40.00'));
        $charge->refresh();

        $this->assertSame(ChargeState::Open, $charge->status);
        $this->assertNull($charge->paid_at, 'Un pago parcial no debe marcar paid_at.');

        $charge->applyPaidAmount(Money::ofDecimal('60.00'));
        $charge->refresh();

        $this->assertSame(ChargeState::Paid, $charge->status);
        $this->assertNotNull($charge->paid_at);
    }

    public function test_un_pago_de_cero_o_negativo_se_rechaza(): void
    {
        $charge = $this->charge();

        foreach (['0.00', '-50.00'] as $amount) {
            try {
                $charge->recordPayment(Money::ofDecimal($amount));
                $this->fail("El importe {$amount} debió rechazarse.");
            } catch (ChargeNotPayable) {
                // Esperado.
            }
        }

        $this->assertSame(0, Payment::query()->count());
    }

    public function test_si_la_reconsulta_tras_anular_deja_revision_no_se_crea_otro_qr(): void
    {
        $charge = $this->charge();
        $old = $charge->payWithQr();

        $gateway = app(FakeGateway::class);
        $gateway->willReturnUnknown();

        try {
            app(ChargeFlow::class)->regenerate($charge, $old);
            $this->fail('Se esperaba ReconsultNeedsReview.');
        } catch (ReconsultNeedsReview) {
            // Esperado.
        }

        $gateway->assertQrCreatedTimes(1);
        $this->assertSame(PaymentStatus::RequiresReview, $old->refresh()->status);
        $this->assertSame(ChargeState::RequiresReview, $charge->refresh()->status);
    }

    public function test_la_reapertura_sin_motivo_previo_no_deja_pipe_colgante(): void
    {
        $charge = $this->charge();
        $payment = $charge->payWithQr();

        // Se rechaza localmente sin motivo (expiró en el banco).
        app(ChargeFlow::class)->settle($payment->refresh(), new ChargeStatusResult(
            status: new RemoteStatus('EXPIRED', ChargeStatus::Expired),
        ));

        $payment->forceFill(['review_reason' => null])->save();

        app(ChargeFlow::class)->settle($payment->refresh(), new ChargeStatusResult(
            status: new RemoteStatus('PAID', ChargeStatus::Paid),
            paidAmount: Money::ofDecimal('100.00'),
            paidAt: now(),
        ));

        $reason = (string) $payment->refresh()->review_reason;

        $this->assertSame('reopened_after_local_reject', $reason);
        $this->assertStringStartsNotWith('|', $reason);
    }

    public function test_la_reapertura_con_monto_distinto_tambien_se_traza(): void
    {
        Event::fake([ReopenedAfterLocalReject::class]);

        $charge = $this->charge('100.00');
        $payment = $charge->payWithQr();

        app(ChargeFlow::class)->settle($payment->refresh(), new ChargeStatusResult(
            status: new RemoteStatus('EXPIRED', ChargeStatus::Expired),
        ));

        app(ChargeFlow::class)->settle($payment->refresh(), new ChargeStatusResult(
            status: new RemoteStatus('PAID', ChargeStatus::Paid),
            paidAmount: Money::ofDecimal('80.00'),
            paidAt: now(),
        ));

        $payment->refresh();

        $this->assertSame(PaymentStatus::RequiresReview, $payment->status);
        $this->assertArrayHasKey('reopened_after_local_reject', (array) $payment->metadata);
        $this->assertStringContainsString('reopened_after_local_reject', (string) $payment->review_reason);
        Event::assertDispatched(ReopenedAfterLocalReject::class);
    }

    public function test_settle_no_falla_en_silencio_si_no_encuentra_el_cobro(): void
    {
        $charge = $this->charge();

        /** @var Payment $payment */
        $payment = $charge->payments()->create([
            'site_id' => 1,
            'status' => PaymentStatus::Processing,
            'method' => PaymentMethod::Qr,
            'currency' => 'BOB',
            'amount_cents' => 1000,
            'idempotency_key' => (string) Str::ulid(),
            'external_id' => 'FAKE-ORPHAN',
        ]);

        // Se le quita el cobro en memoria: `settle()` debe marcarlo en revisión
        // en vez de salir sin hacer nada.
        $payment->setRelation('charge', null);

        app(ChargeFlow::class)->settle($payment, new ChargeStatusResult(
            status: new RemoteStatus('PAID', ChargeStatus::Paid),
            paidAmount: Money::ofDecimal('10.00'),
            paidAt: now(),
        ));

        $payment->refresh();

        $this->assertSame(PaymentStatus::RequiresReview, $payment->status);
        $this->assertSame(__('cobros::messages.errors.orphan_payment'), $payment->review_reason);
    }

    public function test_el_doctor_no_consume_cuota_si_faltan_credenciales(): void
    {
        config(['cobros.rate_limit.max_attempts' => 5, 'cobros.rate_limit.decay_seconds' => 60]);

        $throttle = app(GatewayThrottle::class);
        $throttle->clear('fake', null);

        $before = $throttle->remaining('fake', null);

        $this->artisan('cobros:doctor')->assertFailed();

        // Sin credenciales no se llamó al banco: la cuota no cambió.
        $this->assertSame($before, $throttle->remaining('fake', null));
    }
}

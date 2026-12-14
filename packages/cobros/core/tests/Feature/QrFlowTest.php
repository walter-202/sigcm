<?php

declare(strict_types=1);

namespace Walter\Cobros\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Walter\Cobros\Data\ChargeStatusResult;
use Walter\Cobros\Data\GatewayContext;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Events\ChargePaid;
use Walter\Cobros\Events\LatePaymentReceived;
use Walter\Cobros\Events\PaymentCompleted;
use Walter\Cobros\Events\PaymentNeedsReview;
use Walter\Cobros\Exceptions\CancelNotConfirmed;
use Walter\Cobros\Exceptions\ChargeNotPayable;
use Walter\Cobros\Facades\Cobros;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Money;
use Walter\Cobros\Support\ChargeFlow;
use Walter\Cobros\Support\FakeGateway;
use Walter\Cobros\Tests\TestCase;

final class QrFlowTest extends TestCase
{
    use RefreshDatabase;

    private FakeGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gateway = app(FakeGateway::class);
    }

    private function charge(string $amount = '150.00'): Charge
    {
        return Charge::query()->create([
            'status' => ChargeState::Open,
            'amount_cents' => Money::ofDecimal($amount)->cents,
            'currency' => 'BOB',
            'concept' => 'Consulta médica',
            'site_id' => 1,
        ]);
    }

    public function test_genera_un_qr_y_lo_guarda_en_el_pago(): void
    {
        $charge = $this->charge();

        $payment = $charge->payWithQr();

        $this->assertSame(PaymentStatus::Processing, $payment->status);
        $this->assertSame(PaymentMethod::Qr, $payment->method);
        $this->assertSame('fake', $payment->driver);
        $this->assertSame('FAKE-'.$payment->idempotency_key, $payment->external_id);
        $this->assertNotNull($payment->expires_at);
        $this->assertNotNull($payment->metadata['qr_payload'] ?? null);
        $this->assertSame(1, $charge->payments()->count());

        $this->gateway->assertQrCreated();
    }

    public function test_el_timeout_al_crear_no_genera_un_segundo_qr_y_se_resuelve_consultando(): void
    {
        Event::fake([PaymentNeedsReview::class, PaymentCompleted::class, ChargePaid::class]);

        $this->gateway->willTimeoutOnCreate();

        $charge = $this->charge();
        $payment = $charge->payWithQr();

        // Un solo intento de creación; el pago queda en processing con la razón.
        $this->gateway->assertQrCreatedTimes(1);
        $this->assertSame(PaymentStatus::Processing, $payment->status);
        $this->assertNotNull($payment->review_reason);

        // Al no haber external_id, consultar no crea otro QR.
        $this->gateway->willPayAfter(0);
        $flow = app(ChargeFlow::class);
        $flow->poll($payment->refresh());

        $this->gateway->assertQrCreatedTimes(1);
        $this->assertSame(PaymentStatus::Processing, $payment->refresh()->status);
    }

    public function test_el_pago_confirmado_completa_el_cobro(): void
    {
        Event::fake([PaymentCompleted::class, ChargePaid::class]);
        // (más abajo se afirma que ChargePaid se emite una sola vez)

        $charge = $this->charge();
        $payment = $charge->payWithQr();

        app(ChargeFlow::class)->poll($payment);

        $payment->refresh();
        $charge->refresh();

        $this->assertSame(PaymentStatus::Completed, $payment->status);
        $this->assertSame(ChargeState::Paid, $charge->status);
        $this->assertTrue($charge->paid_amount->equals(Money::ofDecimal('150.00')));
        $this->assertNull($payment->receipt_number);
        $this->assertNotNull($payment->metadata['bank_receipt_number'] ?? null);
        $this->gateway->assertQueried($payment->external_id);
    }

    public function test_charge_paid_se_emite_una_sola_vez_por_pago_con_qr(): void
    {
        Event::fake([ChargePaid::class]);

        $charge = $this->charge();
        $payment = $charge->payWithQr();

        app(ChargeFlow::class)->poll($payment);

        $this->assertSame(ChargeState::Paid, $charge->refresh()->status);
        Event::assertDispatchedTimes(ChargePaid::class, 1);
    }

    public function test_charge_paid_se_emite_una_sola_vez_por_pago_en_efectivo(): void
    {
        Event::fake([ChargePaid::class]);

        $charge = $this->charge('100.00');
        $charge->recordPayment(Money::ofDecimal('100.00'));

        $this->assertSame(ChargeState::Paid, $charge->refresh()->status);
        Event::assertDispatchedTimes(ChargePaid::class, 1);
    }

    public function test_el_vencimiento_local_solo_anula_y_reconsulta_sin_rechazar(): void
    {
        $charge = $this->charge();
        $payment = $charge->payWithQr();

        // El banco aún no cobra; el QR vence localmente.
        $this->gateway->willPayAfter(5);
        $payment->forceFill(['expires_at' => now()->subMinute()])->save();

        app(ChargeFlow::class)->poll($payment->refresh());

        // Se intentó anular y se volvió a consultar, y el pago sigue pendiente.
        $this->gateway->assertCancelled($payment->external_id);
        $this->gateway->assertQueried($payment->external_id);
        $this->assertSame(PaymentStatus::Processing, $payment->refresh()->status);
    }

    public function test_un_pago_tardio_sobre_un_cobro_pagado_va_a_revision(): void
    {
        Event::fake([PaymentNeedsReview::class, LatePaymentReceived::class]);

        $charge = $this->charge('100.00');

        // Primer pago en efectivo: el cobro queda pagado.
        $charge->recordPayment(Money::ofDecimal('100.00'));

        $this->assertTrue($charge->refresh()->isPaid());

        // Llega un QR con el banco informando el pago después.
        $payment = $charge->payWithQr();
        app(ChargeFlow::class)->poll($payment);

        $this->assertSame(PaymentStatus::RequiresReview, $payment->refresh()->status);
        $this->assertSame(ChargeState::RequiresReview, $charge->refresh()->status);

        Event::assertDispatched(PaymentNeedsReview::class);
        Event::assertDispatched(LatePaymentReceived::class);
    }

    public function test_un_monto_distinto_va_a_revision_sin_rechazarse(): void
    {
        Event::fake([PaymentNeedsReview::class]);

        $charge = $this->charge('150.00');
        $payment = $charge->payWithQr();

        // El banco devuelve que pagó 100 en lugar de 150.
        $this->gateway->willPayAfter(0);

        $flow = app(ChargeFlow::class);
        $fake = $this->gateway;

        // Se fuerza un resultado con otro monto consultando y ajustando el DTO.
        $result = $fake->queryChargeStatus((string) $payment->external_id, new GatewayContext(1, 'production'));
        $result = new ChargeStatusResult(
            status: $result->status,
            paidAmount: Money::ofDecimal('100.00'),
            paidAt: $result->paidAt,
            receiptNumber: 'REC-X',
        );

        $flow->settle($payment->refresh(), $result);

        $this->assertSame(PaymentStatus::RequiresReview, $payment->refresh()->status);
        $this->assertSame(ChargeState::RequiresReview, $charge->refresh()->status);
        Event::assertDispatched(PaymentNeedsReview::class);
    }

    public function test_regenerar_anula_el_viejo_y_aplica_el_pago_si_el_viejo_estaba_pagado(): void
    {
        $charge = $this->charge();
        $old = $charge->payWithQr();

        // El banco cobró el QR viejo, aunque localmente íbamos a regenerar.
        $this->gateway->willPayAfter(0);

        $result = app(ChargeFlow::class)->regenerate($charge, $old);

        // No se creó un segundo QR: se aplicó el pago del viejo.
        $this->gateway->assertQrCreatedTimes(1);
        $this->assertSame(PaymentStatus::Completed, $result->status);
        $this->assertSame(ChargeState::Paid, $charge->refresh()->status);
    }

    public function test_regenerar_con_el_viejo_impago_crea_un_qr_nuevo(): void
    {
        $charge = $this->charge();
        $old = $charge->payWithQr();

        // El banco no cobró el viejo y no lo rechaza al anular.
        $this->gateway->willPayAfter(99);

        $new = app(ChargeFlow::class)->regenerate($charge, $old);

        $this->gateway->assertQrCreatedTimes(2);
        $this->gateway->assertCancelled($old->external_id);
        $this->assertNotSame($old->id, $new->id);
        $this->assertSame(PaymentStatus::Processing, $new->status);
        $this->assertSame(PaymentStatus::Cancelled, $old->refresh()->status);
    }

    public function test_el_rechazo_al_anular_bloquea_la_regeneracion(): void
    {
        $charge = $this->charge();
        $old = $charge->payWithQr();

        // El banco rechaza la anulación: regenerar debe fallar sin crear otro QR.
        $this->gateway->willRejectCancel();

        $this->expectException(CancelNotConfirmed::class);

        app(ChargeFlow::class)->regenerate($charge, $old);
    }

    public function test_un_estado_desconocido_va_a_revision_y_no_rechaza(): void
    {
        Event::fake([PaymentNeedsReview::class]);

        $charge = $this->charge();
        $payment = $charge->payWithQr();

        $this->gateway->willReturnUnknown();

        app(ChargeFlow::class)->poll($payment);

        $this->assertSame(PaymentStatus::RequiresReview, $payment->refresh()->status);
        Event::assertDispatched(PaymentNeedsReview::class);
    }

    public function test_el_pago_en_efectivo_se_registra_completado_con_vuelto(): void
    {
        $charge = $this->charge('100.00');

        $payment = $charge->recordPayment(
            amount: Money::ofDecimal('100.00'),
            method: PaymentMethod::Cash,
            received: Money::ofDecimal('150.00'),
        );

        $this->assertSame(PaymentStatus::Completed, $payment->status);
        $this->assertTrue($payment->changeAmount()->equals(Money::ofDecimal('50.00')));
        $this->assertTrue($charge->refresh()->isPaid());
    }

    public function test_un_pago_parcial_suma_al_saldo_y_deja_el_cobro_abierto(): void
    {
        $charge = $this->charge('100.00');

        $charge->recordPayment(Money::ofDecimal('40.00'));

        $charge->refresh();

        // El bug de `setRawAttributes` hacía que el pago parcial no persistiera.
        $this->assertSame(ChargeState::Open, $charge->status);
        $this->assertSame(4000, (int) $charge->getAttribute('paid_amount_cents'));
        $this->assertTrue($charge->balance()->equals(Money::ofDecimal('60.00')));
    }

    public function test_varios_pagos_parciales_completan_el_cobro_solo_al_llegar_al_total(): void
    {
        $charge = $this->charge('100.00');

        $charge->recordPayment(Money::ofDecimal('60.00'));
        $this->assertSame(ChargeState::Open, $charge->refresh()->status);

        $charge->recordPayment(Money::ofDecimal('40.00'));

        $this->assertSame(ChargeState::Paid, $charge->refresh()->status);
        $this->assertSame(10000, (int) $charge->getAttribute('paid_amount_cents'));
    }

    public function test_un_pago_que_excede_el_saldo_queda_en_revision(): void
    {
        $charge = $this->charge('100.00');

        $payment = $charge->recordPayment(Money::ofDecimal('150.00'));

        $this->assertSame(PaymentStatus::RequiresReview, $payment->status);
        $this->assertNotNull($payment->review_reason);
    }

    public function test_no_se_anula_un_cobro_con_pagos_completados(): void
    {
        $charge = $this->charge('100.00');
        $charge->recordPayment(Money::ofDecimal('100.00'));

        $this->expectException(ChargeNotPayable::class);

        $charge->refresh()->void('Error de caja');
    }

    public function test_se_anula_un_cobro_sin_pagos(): void
    {
        $charge = $this->charge();

        $charge->void('Cobro duplicado');

        $this->assertSame(ChargeState::Voided, $charge->refresh()->status);
        $this->assertSame('Cobro duplicado', $charge->void_reason);
    }

    public function test_el_driver_se_puede_extender_por_nombre(): void
    {
        $fake = app(FakeGateway::class);

        Cobros::register('alterno', fn () => $fake);

        $this->assertSame($fake, Cobros::driver('alterno'));
    }
}

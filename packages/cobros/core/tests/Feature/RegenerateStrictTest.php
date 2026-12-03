<?php

declare(strict_types=1);

namespace Walter\Cobros\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Walter\Cobros\Data\ChargeStatusResult;
use Walter\Cobros\Data\RemoteStatus;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Enums\ChargeStatus;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Events\PaymentNeedsReview;
use Walter\Cobros\Events\ReopenedAfterLocalReject;
use Walter\Cobros\Exceptions\CancelNotConfirmed;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Money;
use Walter\Cobros\Support\ChargeFlow;
use Walter\Cobros\Support\FakeGateway;
use Walter\Cobros\Tests\TestCase;

/**
 * Anulación estricta al regenerar (B1) y reapertura tras rechazo local (B2).
 */
final class RegenerateStrictTest extends TestCase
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

    public function test_si_el_banco_no_confirma_la_anulacion_no_se_crea_otro_qr(): void
    {
        $charge = $this->charge();
        $old = $charge->payWithQr();

        // El driver rechaza la anulación: el QR viejo sigue vivo en el banco.
        $gateway = app(FakeGateway::class);
        $gateway->willRejectCancel();

        try {
            app(ChargeFlow::class)->regenerate($charge, $old);
            $this->fail('Se esperaba CancelNotConfirmed.');
        } catch (CancelNotConfirmed) {
            // Esperado.
        }

        // Solo se creó el QR original: no hay riesgo de doble cobro.
        $gateway->assertQrCreatedTimes(1);
        $this->assertSame(PaymentStatus::Processing, $old->refresh()->status);
        $this->assertNotNull($old->refresh()->review_reason);
    }

    public function test_un_timeout_al_anular_tampoco_crea_otro_qr(): void
    {
        $charge = $this->charge();
        $old = $charge->payWithQr();

        $gateway = app(FakeGateway::class);
        $gateway->willTimeoutOnCancel();

        try {
            app(ChargeFlow::class)->regenerate($charge, $old);
            $this->fail('Se esperaba CancelNotConfirmed.');
        } catch (CancelNotConfirmed) {
            // Esperado.
        }

        $gateway->assertQrCreatedTimes(1);
        $this->assertSame(PaymentStatus::Processing, $old->refresh()->status);
    }

    public function test_el_poll_por_vencimiento_sigue_tolerando_el_fallo_de_anulacion(): void
    {
        $charge = $this->charge();
        $payment = $charge->payWithQr();

        $gateway = app(FakeGateway::class);
        $gateway->willFailCancelWhilePending();

        $payment->forceFill(['expires_at' => now()->subMinute()])->save();

        // No lanza: en `poll()` no se crea QR nuevo, así que el fallo de
        // anulación solo se registra.
        app(ChargeFlow::class)->poll($payment->refresh());

        $gateway->assertQrCreatedTimes(1);
        $this->assertSame(PaymentStatus::Processing, $payment->refresh()->status);
    }

    public function test_si_la_anulacion_se_confirma_y_el_viejo_no_se_pago_se_crea_otro_qr(): void
    {
        $charge = $this->charge();
        $old = $charge->payWithQr();

        $gateway = app(FakeGateway::class);
        $gateway->willPayAfter(99);

        $new = app(ChargeFlow::class)->regenerate($charge, $old);

        $gateway->assertQrCreatedTimes(2);
        $gateway->assertCancelled($old->external_id);
        $this->assertNotSame($old->id, $new->id);
        $this->assertSame(PaymentStatus::Cancelled, $old->refresh()->status);
    }

    public function test_si_la_anulacion_se_confirma_y_el_viejo_se_pago_se_aplica_ese_pago(): void
    {
        $charge = $this->charge();
        $old = $charge->payWithQr();

        $gateway = app(FakeGateway::class);
        $gateway->willPayAfter(0);

        $result = app(ChargeFlow::class)->regenerate($charge, $old);

        $gateway->assertQrCreatedTimes(1);
        $this->assertSame(PaymentStatus::Completed, $result->status);
        $this->assertSame(ChargeState::Paid, $charge->refresh()->status);
    }

    public function test_un_pago_rechazado_localmente_que_el_banco_reporta_pagado_se_aplica_y_queda_trazado(): void
    {
        Event::fake([ReopenedAfterLocalReject::class, PaymentNeedsReview::class]);

        $charge = $this->charge();
        $payment = $charge->payWithQr();

        // El banco lo daba por expirado: rechazo local.
        $expirado = new ChargeStatusResult(
            status: new RemoteStatus('EXPIRED', ChargeStatus::Expired),
        );
        app(ChargeFlow::class)->settle($payment->refresh(), $expirado);

        $this->assertSame(PaymentStatus::Rejected, $payment->refresh()->status);

        // Más tarde el banco dice que sí se pagó con el mismo monto.
        $pagado = new ChargeStatusResult(
            status: new RemoteStatus('PAID', ChargeStatus::Paid),
            paidAmount: Money::ofDecimal('100.00'),
            paidAt: now(),
        );
        app(ChargeFlow::class)->settle($payment->refresh(), $pagado);

        $payment->refresh();

        $this->assertSame(PaymentStatus::Completed, $payment->status);
        $this->assertSame(ChargeState::Paid, $charge->refresh()->status);
        $this->assertArrayHasKey('reopened_after_local_reject', (array) $payment->metadata);
        $this->assertStringContainsString('reopened_after_local_reject', (string) $payment->review_reason);
        Event::assertDispatched(ReopenedAfterLocalReject::class);
    }
}

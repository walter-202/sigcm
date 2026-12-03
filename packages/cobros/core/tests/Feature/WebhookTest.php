<?php

declare(strict_types=1);

namespace Walter\Cobros\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Enums\WebhookVerdict;
use Walter\Cobros\Events\PaymentCompleted;
use Walter\Cobros\Jobs\ProcessWebhookCall;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Models\Payment;
use Walter\Cobros\Models\WebhookCall;
use Walter\Cobros\Money;
use Walter\Cobros\Support\ChargeFlow;
use Walter\Cobros\Support\FakeGateway;
use Walter\Cobros\Tests\TestCase;

final class WebhookTest extends TestCase
{
    use RefreshDatabase;

    private FakeGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gateway = app(FakeGateway::class);
    }

    private function chargeWithQr(): array
    {
        $charge = Charge::query()->create([
            'status' => ChargeState::Open,
            'amount_cents' => Money::ofDecimal('100.00')->cents,
            'currency' => 'BOB',
            'concept' => 'Consulta',
            'site_id' => 1,
        ]);

        $payment = $charge->payWithQr();

        return [$charge, $payment];
    }

    public function test_un_aviso_sin_firma_no_marca_pagado_por_si_solo_sino_que_consulta(): void
    {
        [$charge, $payment] = $this->chargeWithQr();

        // El fake responde a la consulta como pagado, así que el aviso termina
        // completando el pago **por la consulta**, no por el aviso en sí.
        $this->gateway->willPayAfter(0);

        $this->postJson('/cobros/webhooks/fake/1', ['external_id' => $payment->external_id])
            ->assertStatus(202)
            ->assertJson(['status' => 'accepted']);

        $call = WebhookCall::query()->latest('id')->firstOrFail();

        $this->assertSame(WebhookVerdict::UnsignedNeedsPoll, $call->verdict);
        $this->assertSame($payment->external_id, $call->external_id);

        // Con cola síncrona el job corre en la petición: lo que importa es que
        // el pago se completó porque se consultó el banco.
        $this->gateway->assertQueried($payment->external_id);
        $this->assertSame(PaymentStatus::Completed, $payment->refresh()->status);
    }

    public function test_un_aviso_sin_firma_no_completa_si_el_banco_sigue_pendiente(): void
    {
        Event::fake([PaymentCompleted::class]);

        [$charge, $payment] = $this->chargeWithQr();

        // El banco todavía no cobró: el aviso no puede inventar el pago.
        $this->gateway->willPayAfter(99);

        $this->postJson('/cobros/webhooks/fake/1', ['external_id' => $payment->external_id])
            ->assertStatus(202);

        $this->assertSame(PaymentStatus::Processing, $payment->refresh()->status);
        Event::assertNotDispatched(PaymentCompleted::class);
    }

    public function test_el_aviso_sin_firma_al_ser_procesado_consulta_el_estado_real(): void
    {
        [$charge, $payment] = $this->chargeWithQr();

        $this->postJson('/cobros/webhooks/fake/1', ['external_id' => $payment->external_id])
            ->assertStatus(202);

        $call = WebhookCall::query()->latest('id')->firstOrFail();

        (new ProcessWebhookCall((int) $call->getKey()))->handle(app(ChargeFlow::class));

        // La consulta al banco sí puede completar el pago.
        $this->assertSame(PaymentStatus::Completed, $payment->refresh()->status);
        $this->assertNotNull($call->refresh()->processed_at);
        $this->assertSame($payment->id, $call->payment_id);
    }

    public function test_una_ip_fuera_de_la_allowlist_recibe_403(): void
    {
        config(['cobros.webhooks.allowed_ips' => ['fake' => ['10.9.9.9']]]);

        $this->postJson('/cobros/webhooks/fake/1', ['external_id' => 'X'])
            ->assertStatus(403)
            ->assertJson(['status' => 'forbidden']);

        $this->assertSame(0, WebhookCall::query()->count(), 'No debe guardarse el aviso rechazado.');
    }

    public function test_una_ip_en_la_allowlist_pasa(): void
    {
        config(['cobros.webhooks.allowed_ips' => ['fake' => ['127.0.0.1']]]);

        $this->postJson('/cobros/webhooks/fake/1', ['external_id' => 'X'])
            ->assertStatus(202);

        $this->assertSame(1, WebhookCall::query()->count());
    }

    public function test_la_allowlist_vacia_no_restringe(): void
    {
        config(['cobros.webhooks.allowed_ips' => []]);

        $this->postJson('/cobros/webhooks/fake/1', ['external_id' => 'X'])
            ->assertStatus(202);
    }

    public function test_la_allowlist_acepta_rangos_cidr(): void
    {
        config(['cobros.webhooks.allowed_ips' => ['fake' => ['127.0.0.0/8']]]);

        $this->postJson('/cobros/webhooks/fake/1', ['external_id' => 'X'])
            ->assertStatus(202);
    }

    public function test_el_payload_del_aviso_se_guarda_redactado(): void
    {
        [$charge, $payment] = $this->chargeWithQr();

        $this->postJson('/cobros/webhooks/fake/1', [
            'external_id' => $payment->external_id,
            'account' => '1234567890123456',
            'token' => 'secreto-del-banco',
        ])->assertStatus(202);

        $call = WebhookCall::query()->latest('id')->firstOrFail();
        $stored = json_encode($call->payload_redacted);

        $this->assertIsString($stored);
        $this->assertStringNotContainsString('1234567890123456', $stored);
        $this->assertStringNotContainsString('secreto-del-banco', $stored);
    }

    public function test_un_aviso_duplicado_no_duplica_el_pago(): void
    {
        [$charge, $payment] = $this->chargeWithQr();

        foreach ([1, 2] as $ignored) {
            $this->postJson('/cobros/webhooks/fake/1', ['external_id' => $payment->external_id])
                ->assertStatus(202);

            $call = WebhookCall::query()->latest('id')->firstOrFail();
            (new ProcessWebhookCall((int) $call->getKey()))->handle(app(ChargeFlow::class));
        }

        $this->assertSame(1, Payment::query()->where('charge_id', $charge->id)->count());
        $this->assertSame(PaymentStatus::Completed, $payment->refresh()->status);
        $this->assertTrue($charge->refresh()->paid_amount->equals(Money::ofDecimal('100.00')));
    }

    public function test_un_aviso_que_no_corresponde_a_ningun_pago_se_registra_sin_romper(): void
    {
        $this->postJson('/cobros/webhooks/fake/1', ['external_id' => 'NO-EXISTE'])
            ->assertStatus(202);

        $call = WebhookCall::query()->latest('id')->firstOrFail();

        (new ProcessWebhookCall((int) $call->getKey()))->handle(app(ChargeFlow::class));

        $this->assertNotNull($call->refresh()->processed_at);
        $this->assertNull($call->payment_id);
    }
}

<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Walter\Cobros\Baneco\BanecoGateway;
use Walter\Cobros\Baneco\Tests\TestCase;
use Walter\Cobros\CobrosManager;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Events\PaymentCompleted;
use Walter\Cobros\Events\PaymentNeedsReview;
use Walter\Cobros\Facades\Cobros;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Models\Credential;
use Walter\Cobros\Money;
use Walter\Cobros\Support\ChargeFlow;
use Walter\Cobros\Support\FakeGateway;

/**
 * Reglas de CLN-01 ejercitadas a través del flujo real del núcleo.
 *
 * Aquí no se prueba el driver aislado, sino que el conjunto (núcleo + driver
 * Baneco) cumpla: el QR viejo pagado no genera otro, la regeneración exige
 * anulación confirmada, el 401 no rompe y el aviso sin firma no cobra.
 */
final class BanecoFlowTest extends TestCase
{
    use RefreshDatabase;

    private const string AES_KEY = '000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cobros.default' => 'baneco',
            'cobros.qr.ttl_seconds' => 900,
            'cache.default' => 'array',
        ]);

        // El manager captura la configuración al registrarse; se reconstruye
        // para que el driver por omisión sea `baneco` en estas pruebas. Al
        // hacerlo se pierden los drivers registrados por los providers, así que
        // se vuelven a registrar aquí.
        $this->app->forgetInstance('cobros');
        $this->app->forgetInstance(CobrosManager::class);

        /** @var CobrosManager $manager */
        $manager = $this->app->make('cobros');
        $manager->register('fake', fn (): FakeGateway => $this->app->make(FakeGateway::class));
        $manager->register('baneco', fn (): BanecoGateway => $this->app->make(BanecoGateway::class));

        $this->credenciales();

    }

    private function credenciales(): void
    {
        $credential = new Credential([
            'driver' => 'baneco',
            'environment' => 'production',
            'is_active' => true,
            'payload' => [
                'username' => 'comercio-1',
                'password' => 'secreto',
                'aes_key' => self::AES_KEY,
                'account_credit' => '1234567890',
                'branch_code' => '001',
            ],
            'public_config' => ['base_url' => 'https://qrsimple.baneco.com.bo'],
        ]);

        // `site_id` es la columna de tenant de la app y no está en `$fillable`.
        $credential->forceFill(['site_id' => 1])->save();
    }

    private function cobro(string $amount = '150.00'): Charge
    {
        return Charge::query()->create([
            'status' => ChargeState::Open,
            'amount_cents' => Money::ofDecimal($amount)->cents,
            'currency' => 'BOB',
            'concept' => 'Consulta médica',
            'site_id' => 1,
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $statusResponses
     */
    private function fakeBanco(array $statusResponses = [], array $createResponse = []): void
    {
        $calls = 0;

        Http::fake(function (Request $request) use (&$calls, $statusResponses, $createResponse) {
            $url = $request->url();

            if (str_contains($url, 'login')) {
                return Http::response(['token' => 'TOKEN', 'responseCode' => '0']);
            }

            if (str_contains($url, 'createQr')) {
                return Http::response($createResponse + [
                    'responseCode' => '0',
                    'qrId' => 'QR-NUEVO',
                    'qr' => 'qr-payload',
                    'status' => '0',
                ]);
            }

            if (str_contains($url, 'cancel')) {
                return Http::response(['responseCode' => '0', 'status' => '9']);
            }

            $response = $statusResponses[$calls] ?? ['status' => '0'];
            $calls++;

            return Http::response($response);
        });
    }

    public function test_el_driver_baneco_queda_registrado_en_el_manager(): void
    {
        $this->assertInstanceOf(BanecoGateway::class, Cobros::driver('baneco'));
    }

    public function test_genera_el_qr_y_lo_guarda_en_el_pago(): void
    {
        $this->fakeBanco();

        $charge = $this->cobro();
        $payment = app(ChargeFlow::class)->startQr($charge);

        $this->assertSame('baneco', $payment->driver);
        $this->assertSame('QR-NUEVO', $payment->external_id);
        $this->assertNotNull($payment->expires_at);
    }

    public function test_el_qr_vencido_se_anula_y_se_reconsulta_sin_rechazar_por_el_reloj_local(): void
    {
        // 1.ª consulta: pendiente. Tras anular, el banco dice pagado.
        $this->fakeBanco([
            ['status' => '0'],
            ['status' => '1', 'amount' => '150.00'],
        ]);

        Event::fake([PaymentCompleted::class, PaymentNeedsReview::class]);

        $charge = $this->cobro();
        $flow = app(ChargeFlow::class);
        $payment = $flow->startQr($charge);

        // Forzar vencimiento local: el reloj local no debe rechazar solo.
        $payment->forceFill(['expires_at' => now()->subMinute()])->save();

        $flow->poll($payment->refresh());

        $this->assertTrue($payment->refresh()->isCompleted());

        // Se anuló antes de reconsultar.
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'cancel'));
    }

    public function test_si_el_qr_viejo_esta_pagado_al_regenerar_no_se_crea_otro(): void
    {
        // status del QR viejo: pagado.
        $this->fakeBanco([['status' => '1', 'amount' => '150.00']]);

        Event::fake([PaymentCompleted::class, PaymentNeedsReview::class]);

        $charge = $this->cobro();
        $flow = app(ChargeFlow::class);
        $old = $flow->startQr($charge);

        $result = $flow->regenerate($charge, $old);

        // Devuelve el mismo pago, ya completado; no hay un segundo QR.
        $this->assertSame($old->getKey(), $result->getKey());
        $this->assertTrue($result->isCompleted());

        $creates = collect(Http::recorded())
            ->filter(fn (array $pair): bool => str_contains($pair[0]->url(), 'createQr'))
            ->count();

        $this->assertSame(1, $creates, 'No debe generarse un segundo QR tras detectar el pago.');
    }

    public function test_regenerar_crea_un_qr_nuevo_cuando_el_viejo_quedo_anulado(): void
    {
        $calls = 0;

        Http::fake(function (Request $request) use (&$calls) {
            $url = $request->url();

            if (str_contains($url, 'login')) {
                return Http::response(['token' => 'TOKEN']);
            }

            if (str_contains($url, 'cancel')) {
                return Http::response(['status' => '9']);
            }

            if (str_contains($url, 'createQr')) {
                return Http::response(['qrId' => 'QR-'.(++$calls), 'qr' => 'payload', 'status' => '0']);
            }

            // El banco confirma que el viejo quedó anulado (9).
            return Http::response(['status' => '9']);
        });

        $charge = $this->cobro();
        $flow = app(ChargeFlow::class);
        $old = $flow->startQr($charge);

        $new = $flow->regenerate($charge, $old);

        $this->assertNotSame($old->getKey(), $new->getKey());
        $this->assertSame('QR-2', $new->external_id);
    }

    public function test_un_401_durante_el_flujo_no_rompe_el_pago(): void
    {
        $login = 0;

        Http::fake(function (Request $request) use (&$login) {
            $url = $request->url();

            if (str_contains($url, 'login')) {
                $login++;

                return Http::response(['token' => 'TOKEN-'.$login]);
            }

            if (str_contains($url, 'createQr')) {
                return Http::response(['qrId' => 'QR-1', 'qr' => 'payload', 'status' => '0']);
            }

            // Primer status con token viejo: 401; con el nuevo: pagado.
            if ($request->hasHeader('Authorization', 'Bearer TOKEN-1')) {
                return Http::response([], 401);
            }

            return Http::response(['status' => '1', 'amount' => '150.00']);
        });

        Event::fake([PaymentCompleted::class]);

        $charge = $this->cobro();
        $flow = app(ChargeFlow::class);
        $payment = $flow->startQr($charge);

        $flow->poll($payment);

        $this->assertTrue($payment->refresh()->isCompleted());
        $this->assertSame(2, $login);
    }

    public function test_un_aviso_sin_firma_no_cobra_por_si_solo(): void
    {
        // El banco, consultado, dice pendiente: el aviso «pagado» no basta.
        $this->fakeBanco([['status' => '0']]);

        $charge = $this->cobro();
        $flow = app(ChargeFlow::class);
        $payment = $flow->startQr($charge);

        $this->postJson('/cobros/webhooks/qrsimple/notifyPaymentQR?site_id=1', [
            'qrId' => 'QR-NUEVO',
            'status' => '1',
            'amount' => '150.00',
        ])->assertStatus(202);

        // El aviso no cambió el pago por sí mismo.
        $this->assertFalse($payment->refresh()->isCompleted());
    }

    public function test_un_pago_tardio_o_de_monto_distinto_va_a_revision(): void
    {
        $this->fakeBanco([['status' => '1', 'amount' => '100.00']]);

        Event::fake([PaymentNeedsReview::class, PaymentCompleted::class]);

        $charge = $this->cobro('150.00');
        $flow = app(ChargeFlow::class);
        $payment = $flow->startQr($charge);

        $flow->poll($payment);

        $payment->refresh();

        $this->assertTrue($payment->needsReview());
        $this->assertSame(10000, $payment->received_cents);
        Event::assertDispatched(PaymentNeedsReview::class);
        Event::assertNotDispatched(PaymentCompleted::class);
    }

    public function test_el_driver_no_abre_transacciones_propias_al_llamar_al_banco(): void
    {
        $niveles = [];

        Http::fake(function (Request $request) use (&$niveles) {
            if (str_contains($request->url(), 'login')) {
                return Http::response(['token' => 'TOKEN']);
            }

            // Nivel de transacción de la conexión durante la llamada.
            $niveles[] = DB::connection()->transactionLevel();

            return Http::response(['qrId' => 'QR-1', 'qr' => 'payload', 'status' => '0']);
        });

        // Nivel de referencia: `RefreshDatabase` envuelve la prueba en una
        // transacción, así que lo que se compara es que el driver no añada
        // niveles propios alrededor de la llamada HTTP.
        $base = DB::connection()->transactionLevel();

        app(ChargeFlow::class)->startQr($this->cobro());

        $this->assertNotEmpty($niveles);

        foreach ($niveles as $nivel) {
            $this->assertSame($base, $nivel, 'El driver no debe abrir transacciones alrededor de la llamada al banco.');
        }
    }
}

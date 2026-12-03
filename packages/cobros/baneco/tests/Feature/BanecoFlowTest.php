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

    private const string AES_KEY = '40A318B299F245C2B697176723088629';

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
            'public_config' => ['base_url' => 'https://apimkt.baneco.com.bo/ApiGateway'],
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
        $creates = 0;

        Http::fake(function (Request $request) use (&$calls, &$creates, $statusResponses, $createResponse) {
            $url = $request->url();

            if (str_contains($url, 'authenticate')) {
                return Http::response(['token' => 'TOKEN', 'responseCode' => '0']);
            }

            if (str_contains($url, 'generateQR')) {
                $creates++;

                return Http::response($createResponse + [
                    'responseCode' => 0,
                    'qrId' => 'QR-NUEVO-'.$creates,
                    'qrImage' => 'qr-image-base64',
                ]);
            }

            if (str_contains($url, 'cancelQR')) {
                return Http::response(['responseCode' => 0]);
            }

            $response = $statusResponses[$calls] ?? ['responseCode' => 0, 'statusQrCode' => 0];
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
        $this->assertStringStartsWith('QR-NUEVO-', (string) $payment->external_id);
        $this->assertNotNull($payment->expires_at);
    }

    public function test_el_qr_vencido_se_anula_y_se_reconsulta_sin_rechazar_por_el_reloj_local(): void
    {
        // Secuencia: consulta pendiente → confirmación de anulación (9) →
        // reconsulta que revela el pago.
        $this->fakeBanco([
            ['responseCode' => 0, 'statusQrCode' => 0],
            ['responseCode' => 0, 'statusQrCode' => 9],
            ['responseCode' => 0, 'statusQrCode' => 1, 'payment' => [['amount' => 150.00]]],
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

    public function test_si_el_qr_viejo_esta_pagado_al_regenerar_se_aplica_ese_pago(): void
    {
        // El banco pagó justo antes de regenerar: la anulación no confirma el 9
        // (el QR ya está pagado) y la reconsulta revela el pago.
        $paid = [
            'responseCode' => 0,
            'statusQrCode' => 1,
            'payment' => [[
                'qrId' => 'QR-NUEVO-1',
                'transactionId' => '1236342',
                'paymentDate' => '2026-12-03T00:00:00',
                'paymentTime' => '10:15:00',
                'currency' => 'BOB',
                'amount' => 150.00,
            ]],
        ];

        $this->fakeBanco([$paid, $paid]);

        Event::fake([PaymentCompleted::class, PaymentNeedsReview::class]);

        $charge = $this->cobro();
        $flow = app(ChargeFlow::class);
        $old = $flow->startQr($charge);

        $result = $flow->regenerate($charge, $old);

        // Devuelve el mismo pago, ya completado; no hay un segundo QR.
        $this->assertSame($old->getKey(), $result->getKey());
        $this->assertTrue($result->isCompleted());

        $creates = collect(Http::recorded())
            ->filter(fn (array $pair): bool => str_contains($pair[0]->url(), 'generateQR'))
            ->count();

        $this->assertSame(1, $creates, 'No debe generarse un segundo QR tras detectar el pago.');
    }

    public function test_regenerar_crea_un_qr_nuevo_cuando_el_viejo_quedo_anulado(): void
    {
        $creates = 0;

        Http::fake(function (Request $request) use (&$creates) {
            $url = $request->url();

            if (str_contains($url, 'authenticate')) {
                return Http::response(['responseCode' => 0, 'token' => 'TOKEN']);
            }

            if (str_contains($url, 'cancelQR')) {
                return Http::response(['responseCode' => 0]);
            }

            if (str_contains($url, 'generateQR')) {
                $creates++;

                return Http::response(['responseCode' => 0, 'qrId' => 'QR-'.$creates, 'qrImage' => 'img']);
            }

            // El banco confirma que el viejo quedó anulado (9).
            return Http::response(['responseCode' => 0, 'statusQrCode' => 9]);
        });

        $charge = $this->cobro();
        $flow = app(ChargeFlow::class);
        $old = $flow->startQr($charge);

        $new = $flow->regenerate($charge, $old);

        $this->assertNotSame($old->getKey(), $new->getKey());
        $this->assertSame('QR-2', $new->external_id);
        $this->assertSame(2, $creates);
    }

    public function test_un_401_durante_el_flujo_no_rompe_el_pago(): void
    {
        $login = 0;

        Http::fake(function (Request $request) use (&$login) {
            $url = $request->url();

            if (str_contains($url, 'authenticate')) {
                $login++;

                return Http::response(['responseCode' => 0, 'token' => 'TOKEN-'.$login]);
            }

            if (str_contains($url, 'generateQR')) {
                return Http::response(['responseCode' => 0, 'qrId' => 'QR-1', 'qrImage' => 'img']);
            }

            // Primer status con token viejo: 401; con el nuevo: pagado.
            if ($request->hasHeader('Authorization', 'Bearer TOKEN-1')) {
                return Http::response([], 401);
            }

            return Http::response(['responseCode' => 0, 'statusQrCode' => 1, 'payment' => [['amount' => 150.00]]]);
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
        $this->fakeBanco([['responseCode' => 0, 'statusQrCode' => 0]]);

        $charge = $this->cobro();
        $flow = app(ChargeFlow::class);
        $payment = $flow->startQr($charge);

        $this->postJson('/cobros/webhooks/qrsimple/notifyPaymentQR?site_id=1', [
            'qrId' => (string) $payment->external_id,
            'status' => '1',
            'amount' => '150.00',
        ])->assertStatus(200)
            ->assertExactJson(['responseCode' => 0, 'message' => '']);

        // El aviso no cambió el pago por sí mismo.
        $this->assertFalse($payment->refresh()->isCompleted());
    }

    public function test_un_pago_tardio_o_de_monto_distinto_va_a_revision(): void
    {
        $this->fakeBanco([['responseCode' => 0, 'statusQrCode' => 1, 'payment' => [['amount' => 100.00]]]]);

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
            if (str_contains($request->url(), 'authenticate')) {
                return Http::response(['responseCode' => 0, 'token' => 'TOKEN']);
            }

            // Nivel de transacción de la conexión durante la llamada.
            $niveles[] = DB::connection()->transactionLevel();

            return Http::response(['responseCode' => 0, 'qrId' => 'QR-1', 'qrImage' => 'img']);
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

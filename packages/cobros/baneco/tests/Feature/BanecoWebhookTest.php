<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Walter\Cobros\Baneco\BanecoServiceProvider;
use Walter\Cobros\Baneco\Tests\TestCase;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Enums\WebhookVerdict;
use Walter\Cobros\Http\Middleware\VerifyWebhookIp;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Models\Credential;
use Walter\Cobros\Models\Payment;
use Walter\Cobros\Models\WebhookCall;

/**
 * El alias `qrsimple/notifyPaymentQR` debe respetar la allowlist de IP del
 * núcleo y contestar el ack que espera Baneco.
 */
final class BanecoWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const string AES_KEY = '40A318B299F245C2B697176723088629';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cobros.default' => 'baneco',
            'cobros.webhooks.middleware' => [],
            'cache.default' => 'array',
        ]);

        Http::fake([
            '*/api/qrsimple/v2/statusQR/*' => Http::response(['responseCode' => 0, 'statusQrCode' => 0]),
        ]);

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

        $credential->forceFill(['site_id' => 1])->save();
    }

    public function test_la_ruta_del_alias_esta_registrada_con_el_driver_por_omision(): void
    {
        $route = Route::getRoutes()->getByName('cobros.baneco.notify');

        $this->assertNotNull($route);
        $this->assertContains('POST', $route->methods());
        $this->assertStringContainsString(BanecoServiceProvider::NOTIFY_ROUTE, $route->uri());
        // El middleware de IP necesita `driver` para buscar allowed_ips['baneco'].
        $this->assertSame('baneco', $route->defaults['driver'] ?? null);
    }

    public function test_la_ruta_del_alias_usa_el_middleware_de_ip_del_nucleo(): void
    {
        $route = Route::getRoutes()->getByName('cobros.baneco.notify');

        $this->assertNotNull($route);
        $this->assertContains(
            VerifyWebhookIp::class,
            $route->gatherMiddleware(),
        );
    }

    public function test_una_ip_fuera_de_la_allowlist_recibe_403_en_el_alias(): void
    {
        config(['cobros.webhooks.allowed_ips' => ['baneco' => ['10.9.9.9']]]);

        // Se invoca el middleware con la ruta del alias tal como la ve el
        // servidor: `driver` llega por el default y el middleware encuentra
        // `allowed_ips['baneco']`.
        $route = Route::getRoutes()->getByName('cobros.baneco.notify');
        $this->assertNotNull($route);

        $route->bind(Request::create('/cobros/webhooks/qrsimple/notifyPaymentQR', 'POST'));

        $request = Request::create('/cobros/webhooks/qrsimple/notifyPaymentQR', 'POST');
        $request->setRouteResolver(fn () => $route);
        $request->server->set('REMOTE_ADDR', '203.0.113.7');

        $middleware = new VerifyWebhookIp;
        $response = $middleware->handle($request, fn () => response()->json(['ok' => true]));

        $this->assertSame(403, $response->getStatusCode());
    }

    public function test_una_ip_listada_pasa_el_middleware_en_el_alias(): void
    {
        config(['cobros.webhooks.allowed_ips' => ['baneco' => ['10.9.9.9']]]);

        $route = Route::getRoutes()->getByName('cobros.baneco.notify');
        $this->assertNotNull($route);

        $route->bind(Request::create('/cobros/webhooks/qrsimple/notifyPaymentQR', 'POST'));

        $request = Request::create('/cobros/webhooks/qrsimple/notifyPaymentQR', 'POST');
        $request->setRouteResolver(fn () => $route);
        $request->server->set('REMOTE_ADDR', '10.9.9.9');

        $middleware = new VerifyWebhookIp;
        $response = $middleware->handle($request, fn () => response()->json(['ok' => true]));

        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_el_alias_no_se_salta_la_allowlist_como_hacia_antes(): void
    {
        // Regresión del QA: el alias hereda el middleware de IP del núcleo.
        $route = Route::getRoutes()->getByName('cobros.baneco.notify');

        $this->assertNotNull($route);
        $this->assertContains(
            VerifyWebhookIp::class,
            $route->gatherMiddleware(),
        );
        $this->assertSame('baneco', $route->defaults['driver'] ?? null);
    }

    public function test_la_sede_se_resuelve_por_el_qr_id_y_no_por_el_query(): void
    {
        // Sede 1 con secreto, sede 2 sin secreto.
        $this->credencial(1, 'secreto-sede-1');
        $this->credencial(2, null);

        $pago = $this->pago('QR-SEDE-1', siteId: 1);

        // Aviso SIN firma a ?site_id=2 con el qrId de la sede 1: si el query
        // mandara, se verificaría contra la sede 2 (sin secreto) y colaría.
        $this->postJson('/cobros/webhooks/qrsimple/notifyPaymentQR?site_id=2', [
            'payment' => ['qrId' => 'QR-SEDE-1', 'transactionId' => '3161056', 'amount' => 88],
        ])->assertStatus(200);

        $call = WebhookCall::query()->withoutGlobalScopes()->latest('id')->firstOrFail();

        // Se verificó con la credencial de la sede dueña (1), no con la 2.
        $this->assertSame(1, (int) $call->site_id);
        $this->assertSame('QR-SEDE-1', $call->external_id);
        $this->assertSame(WebhookVerdict::UnsignedNeedsPoll, $call->verdict);
        $this->assertSame($pago->getKey(), $call->payment_id);
    }

    public function test_un_aviso_sin_site_id_resuelve_la_sede_del_pago(): void
    {
        $this->credencial(1, null);

        $pago = $this->pago('QR-SIN-QUERY', siteId: 1);

        // Cuerpo oficial del aviso, sin ?site_id.
        $this->postJson('/cobros/webhooks/qrsimple/notifyPaymentQR', [
            'payment' => [
                'qrId' => 'QR-SIN-QUERY',
                'transactionId' => '3161056',
                'amount' => 88,
                'senderName' => 'NOMBRECLIENTE 409182',
            ],
        ])->assertStatus(200)->assertExactJson(['responseCode' => 0, 'message' => '']);

        $call = WebhookCall::query()->withoutGlobalScopes()->latest('id')->firstOrFail();

        $this->assertSame(1, (int) $call->site_id);
        $this->assertSame('QR-SIN-QUERY', $call->external_id);
        $this->assertSame($pago->getKey(), $call->payment_id);

        // No se persistieron datos del pagador.
        $payload = (string) json_encode($call->payload_redacted);
        $this->assertStringNotContainsString('NOMBRECLIENTE', $payload);
        $this->assertStringNotContainsString('409182', $payload);
    }

    public function test_un_qr_id_desconocido_no_usa_credenciales_de_ningun_comercio(): void
    {
        $this->credencial(1, null);

        $this->postJson('/cobros/webhooks/qrsimple/notifyPaymentQR?site_id=1', [
            'payment' => ['qrId' => 'QR-QUE-NO-EXISTE', 'transactionId' => '999'],
        ])->assertStatus(200)->assertExactJson(['responseCode' => 0, 'message' => '']);

        $call = WebhookCall::query()->withoutGlobalScopes()->latest('id')->firstOrFail();

        // Sin pago conocido no se atribuye a la sede del query ni se encola poll.
        $this->assertNull($call->site_id);
        $this->assertNull($call->payment_id);
    }

    public function test_un_aviso_de_otra_sede_no_pollea_el_pago_ajeno(): void
    {
        $this->credencial(1, 'secreto-sede-1');
        $this->credencial(2, 'secreto-sede-2');

        $pagoSede1 = $this->pago('QR-AJENO', siteId: 1);

        // Aviso a ?site_id=2 con el qrId de la sede 1 y firma de la sede 2.
        $body = (string) json_encode(['payment' => ['qrId' => 'QR-AJENO']]);

        $this->call(
            'POST',
            '/cobros/webhooks/qrsimple/notifyPaymentQR?site_id=2',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X-BANECO-SIGNATURE' => hash_hmac('sha256', $body, 'secreto-sede-2'),
            ],
            $body,
        )->assertStatus(200);

        $call = WebhookCall::query()->withoutGlobalScopes()->latest('id')->firstOrFail();

        // Se validó contra el secreto de la sede dueña: la firma no coincide.
        $this->assertSame(1, (int) $call->site_id);
        $this->assertSame(WebhookVerdict::Invalid, $call->verdict);
        $this->assertNull($call->payment_id);
        $this->assertSame(0, (int) $pagoSede1->fresh()?->poll_attempts);
    }

    public function test_un_aviso_desde_cualquier_ip_sin_allowlist_tambien_recibe_el_ack(): void
    {
        // Sin lista configurada el middleware no restringe (modo abierto).
        $this->postJson('/cobros/webhooks/qrsimple/notifyPaymentQR?site_id=1', [
            'qrId' => 'QR-1',
        ])
            ->assertStatus(200)
            ->assertExactJson(['responseCode' => 0, 'message' => '']);
    }

    private function credencial(int $siteId, ?string $webhookSecret): void
    {
        $payload = [
            'username' => 'comercio-'.$siteId,
            'password' => 'secreto',
            'aes_key' => self::AES_KEY,
            'account_credit' => '1234567890',
            'branch_code' => '001',
        ];

        if ($webhookSecret !== null) {
            $payload['webhook_secret'] = $webhookSecret;
        }

        $existing = Credential::query()
            ->withoutGlobalScopes()
            ->where('driver', 'baneco')
            ->where('environment', 'production')
            ->where('site_id', $siteId)
            ->first();

        $credential = $existing ?? new Credential([
            'driver' => 'baneco',
            'environment' => 'production',
        ]);

        $credential->fill([
            'is_active' => true,
            'payload' => $payload,
            'public_config' => ['base_url' => 'https://apimkt.baneco.com.bo/ApiGateway'],
        ]);

        $credential->forceFill(['site_id' => $siteId])->save();
    }

    private function pago(string $qrId, int $siteId): Payment
    {
        $charge = Charge::query()->create([
            'status' => ChargeState::Open,
            'amount_cents' => 8800,
            'currency' => 'BOB',
            'concept' => 'Consulta',
            'site_id' => $siteId,
        ]);

        $payment = new Payment([
            'charge_id' => $charge->getKey(),
            'status' => PaymentStatus::Processing,
            'method' => PaymentMethod::Qr,
            'driver' => 'baneco',
            'currency' => 'BOB',
            'amount_cents' => 8800,
            'idempotency_key' => (string) Str::ulid(),
            'external_id' => $qrId,
            'expires_at' => now()->addMinutes(15),
        ]);

        $payment->forceFill(['site_id' => $siteId])->save();

        return $payment;
    }
}

<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Walter\Cobros\Baneco\BanecoServiceProvider;
use Walter\Cobros\Baneco\Tests\TestCase;
use Walter\Cobros\Http\Middleware\VerifyWebhookIp;
use Walter\Cobros\Models\Credential;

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

    public function test_un_aviso_desde_cualquier_ip_sin_allowlist_tambien_recibe_el_ack(): void
    {
        // Sin lista configurada el middleware no restringe (modo abierto).
        $this->postJson('/cobros/webhooks/qrsimple/notifyPaymentQR?site_id=1', [
            'qrId' => 'QR-1',
        ])
            ->assertStatus(200)
            ->assertExactJson(['responseCode' => 0, 'message' => '']);
    }
}

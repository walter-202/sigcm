<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Walter\Cobros\Baneco\BanecoGateway;
use Walter\Cobros\Baneco\Exceptions\BanecoRejected;
use Walter\Cobros\Baneco\Support\BanecoCrypto;
use Walter\Cobros\Baneco\Tests\TestCase;
use Walter\Cobros\Data\GatewayContext;
use Walter\Cobros\Data\QrRequest;
use Walter\Cobros\Exceptions\AmbiguousOutcome;
use Walter\Cobros\Exceptions\AuthFailed;
use Walter\Cobros\Exceptions\InvalidCredentials;
use Walter\Cobros\Money;

final class BanecoClientTest extends TestCase
{
    private const string AES_KEY = '40A318B299F245C2B697176723088629';

    public function test_autentica_en_el_endpoint_real_y_reusa_el_token(): void
    {
        Http::fake([
            '*/api/authentication/authenticate' => Http::response(['responseCode' => 0, 'token' => 'TOKEN-1']),
            '*/api/qrsimple/v2/statusQR/*' => Http::response(['responseCode' => 0, 'statusQrCode' => 0]),
        ]);

        $gateway = $this->gateway();
        $context = $this->context();

        $gateway->queryChargeStatus('QR-1', $context);
        $gateway->queryChargeStatus('QR-2', $context);

        // 1 login + 2 consultas: el token se reutiliza.
        $this->assertSame(1, $this->callsTo('/api/authentication/authenticate'));
        $this->assertSame(2, $this->callsTo('/api/qrsimple/v2/statusQR/'));

        // El login manda `userName` y la contraseña cifrada.
        $login = $this->firstRequestTo('/api/authentication/authenticate');
        $this->assertNotNull($login);
        $data = $login->data();
        $this->assertSame('comercio-1', $data['userName']);
        $this->assertArrayNotHasKey('username', $data);

        $crypto = new BanecoCrypto(self::AES_KEY);
        $this->assertSame('secreto', $crypto->decrypt((string) $data['password']));
    }

    public function test_ante_un_401_reloguea_y_reintenta_una_sola_vez(): void
    {
        $login = 0;

        Http::fake(function (Request $request) use (&$login) {
            if (str_contains($request->url(), 'authenticate')) {
                $login++;

                return Http::response(['responseCode' => 0, 'token' => 'TOKEN-'.$login]);
            }

            if ($request->hasHeader('Authorization', 'Bearer TOKEN-1')) {
                return Http::response(['responseCode' => 401], 401);
            }

            return Http::response(['responseCode' => 0, 'statusQrCode' => 1]);
        });

        $result = $this->gateway()->queryChargeStatus('QR-1', $this->context());

        $this->assertTrue($result->isPaid());
        $this->assertSame(2, $login, 'Debe reloguear exactamente una vez.');
    }

    public function test_un_segundo_401_consecutivo_falla_la_autenticacion(): void
    {
        Http::fake([
            '*/api/authentication/authenticate' => Http::response(['responseCode' => 0, 'token' => 'TOKEN']),
            '*/api/qrsimple/v2/statusQR/*' => Http::response(['responseCode' => 401], 401),
        ]);

        $this->expectException(AuthFailed::class);

        $this->gateway()->queryChargeStatus('QR-1', $this->context());
    }

    public function test_el_password_viaja_cifrado_con_la_llave_del_comercio(): void
    {
        Http::fake([
            '*/api/authentication/authenticate' => Http::response(['responseCode' => 0, 'token' => 'TOKEN']),
            '*/api/qrsimple/v2/statusQR/*' => Http::response(['responseCode' => 0, 'statusQrCode' => 0]),
        ]);

        $this->gateway()->queryChargeStatus('QR-1', $this->context());

        $data = $this->firstRequestTo('/api/authentication/authenticate')?->data();
        $this->assertIsArray($data);
        $this->assertNotSame('secreto', $data['password']);

        $crypto = new BanecoCrypto(self::AES_KEY);
        $this->assertSame('secreto', $crypto->decrypt((string) $data['password']));
    }

    public function test_un_response_code_distinto_de_cero_es_error_de_negocio(): void
    {
        Http::fake([
            '*/api/authentication/authenticate' => Http::response(['responseCode' => 0, 'token' => 'TOKEN']),
            '*/api/qrsimple/v2/statusQR/*' => Http::response([
                'responseCode' => 1,
                'message' => 'Error de negocio',
            ]),
        ]);

        try {
            $this->gateway()->queryChargeStatus('QR-1', $this->context());
            $this->fail('Se esperaba BanecoRejected.');
        } catch (BanecoRejected $exception) {
            $this->assertSame('1', $exception->bankCode);
            // El mensaje del banco no viaja en la excepción pública.
            $this->assertStringNotContainsString('Error de negocio', $exception->getMessage());
        }
    }

    public function test_un_fallo_de_conexion_es_ambiguo_y_no_silencio(): void
    {
        Http::fake([
            '*/api/authentication/authenticate' => Http::response(['responseCode' => 0, 'token' => 'TOKEN']),
            '*/api/qrsimple/v2/statusQR/*' => fn () => throw new ConnectionException('timeout'),
        ]);

        $this->expectException(AmbiguousOutcome::class);

        $this->gateway()->queryChargeStatus('QR-1', $this->context());
    }

    public function test_desa_bloqueado_en_produccion_no_hace_ninguna_llamada(): void
    {
        Http::fake();

        try {
            $this->gateway()->createQr(
                $this->sampleQrRequest(),
                $this->context(baseUrl: 'https://apimktdesa.baneco.com.bo/ApiGateway', production: true),
            );
            $this->fail('Se esperaba el rechazo del ambiente DESA en producción.');
        } catch (InvalidCredentials $exception) {
            $this->assertStringContainsString('DESA', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_la_anulacion_usa_delete_con_el_cuerpo_json(): void
    {
        Http::fake([
            '*/api/authentication/authenticate' => Http::response(['responseCode' => 0, 'token' => 'TOKEN']),
            '*/api/qrsimple/cancelQR' => Http::response(['responseCode' => 0]),
            '*/api/qrsimple/v2/statusQR/*' => Http::response(['responseCode' => 0, 'statusQrCode' => 9]),
        ]);

        $this->gateway()->cancelQr('QR-1', $this->context());

        $cancel = $this->firstRequestTo('/api/qrsimple/cancelQR');
        $this->assertNotNull($cancel);
        $this->assertSame('DELETE', $cancel->method());
        $this->assertSame('QR-1', $cancel->data()['qrId']);
    }

    public function test_el_ttl_del_token_sale_del_exp_del_jwt(): void
    {
        $jwt = $this->jwt(['exp' => now()->addSeconds(600)->getTimestamp()]);

        Http::fake([
            '*/api/authentication/authenticate' => Http::response(['responseCode' => 0, 'token' => $jwt]),
            '*/api/qrsimple/v2/statusQR/*' => Http::response(['responseCode' => 0, 'statusQrCode' => 0]),
        ]);

        $this->gateway()->queryChargeStatus('QR-1', $this->context());

        // 600 - 120 de margen = 480 s cacheados: pasados 481 s se vuelve a pedir.
        $this->travel(481)->seconds();
        $this->gateway()->queryChargeStatus('QR-2', $this->context());

        $this->assertSame(2, $this->callsTo('/api/authentication/authenticate'));
    }

    public function test_la_clave_de_cache_del_token_cambia_con_el_usuario_o_la_cuenta(): void
    {
        Http::fake([
            '*/api/authentication/authenticate' => Http::response(['responseCode' => 0, 'token' => 'TOKEN']),
            '*/api/qrsimple/v2/statusQR/*' => Http::response(['responseCode' => 0, 'statusQrCode' => 0]),
        ]);

        $this->gateway()->queryChargeStatus('QR-1', $this->context());
        $this->gateway()->queryChargeStatus('QR-2', $this->context(overrides: ['account_credit' => '999']));

        // Otro comercio no reutiliza el token del anterior.
        $this->assertSame(2, $this->callsTo('/api/authentication/authenticate'));
    }

    // ------------------------------------------------------------------

    private function gateway(): BanecoGateway
    {
        return $this->app->make(BanecoGateway::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function context(
        string $baseUrl = 'https://apimkt.baneco.com.bo/ApiGateway',
        bool $production = false,
        array $overrides = [],
    ): GatewayContext {
        return new GatewayContext(
            tenantId: 1,
            environment: $production ? 'production' : 'testing',
            credentials: [
                'username' => 'comercio-1',
                'password' => 'secreto',
                'aes_key' => self::AES_KEY,
                'account_credit' => '1234567890',
                'branch_code' => '001',
                ...$overrides,
            ],
            options: ['base_url' => $baseUrl],
        );
    }

    private function sampleQrRequest(): QrRequest
    {
        return new QrRequest(
            reference: 'TEST-1',
            amount: Money::ofDecimal('150.00'),
            description: 'Consulta',
            expiresAt: new \DateTimeImmutable('+15 minutes'),
            idempotencyKey: '01JTESTULID0000000000000000',
        );
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function jwt(array $claims): string
    {
        $encode = fn (array $data): string => rtrim(strtr(base64_encode((string) json_encode($data)), '+/', '-_'), '=');

        return $encode(['alg' => 'HS256']).'.'.$encode($claims).'.firma';
    }

    private function callsTo(string $fragment): int
    {
        return collect(Http::recorded())
            ->filter(fn (array $pair): bool => str_contains($pair[0]->url(), $fragment))
            ->count();
    }

    private function firstRequestTo(string $fragment): ?Request
    {
        $pair = collect(Http::recorded())
            ->first(fn (array $pair): bool => str_contains($pair[0]->url(), $fragment));

        return $pair[0] ?? null;
    }
}

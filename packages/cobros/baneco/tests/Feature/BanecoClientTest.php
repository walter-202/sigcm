<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Walter\Cobros\Baneco\BanecoGateway;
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
    private const string AES_KEY = '000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f';

    protected function setUp(): void
    {
        parent::setUp();

        config(['cobros.baneco.token_ttl_seconds' => 1500]);
    }

    public function test_autentica_una_sola_vez_y_reusa_el_token_cacheado(): void
    {
        Http::fake([
            '*/qrsimple/login' => Http::response(['token' => 'TOKEN-1', 'responseCode' => '0']),
            '*/qrsimple/status' => Http::response(['status' => '0']),
        ]);

        $gateway = $this->gateway();
        $context = $this->context();

        $gateway->queryChargeStatus('QR-1', $context);
        $gateway->queryChargeStatus('QR-2', $context);

        Http::assertSentCount(3); // 1 login + 2 consultas
        $this->assertSame(1, $this->loginCalls());
    }

    public function test_ante_un_401_reloguea_y_reintenta_una_sola_vez(): void
    {
        $login = 0;

        Http::fake(function (Request $request) use (&$login) {
            if (str_contains($request->url(), 'login')) {
                $login++;

                return Http::response(['token' => 'TOKEN-'.$login, 'responseCode' => '0']);
            }

            // El primer status con el token viejo vence; con el nuevo funciona.
            if ($request->hasHeader('Authorization', 'Bearer TOKEN-1')) {
                return Http::response(['message' => 'expired'], 401);
            }

            return Http::response(['status' => '1', 'amount' => '150.00']);
        });

        $result = $this->gateway()->queryChargeStatus('QR-1', $this->context());

        $this->assertTrue($result->isPaid());
        $this->assertSame(2, $login, 'Debe reloguear exactamente una vez.');
        $this->assertSame(4, $this->totalCalls()); // login, status 401, login, status ok
    }

    public function test_un_segundo_401_consecutivo_falla_la_autenticacion(): void
    {
        Http::fake([
            '*/qrsimple/login' => Http::response(['token' => 'TOKEN', 'responseCode' => '0']),
            '*/qrsimple/*' => Http::response(['message' => 'expired'], 401),
        ]);

        $this->expectException(AuthFailed::class);

        $this->gateway()->queryChargeStatus('QR-1', $this->context());
    }

    public function test_el_password_viaja_cifrado_con_la_llave_del_comercio(): void
    {
        $captured = null;

        Http::fake(function (Request $request) use (&$captured) {
            if (str_contains($request->url(), 'login')) {
                $captured = $request->data();
            }

            return Http::response(['token' => 'TOKEN', 'responseCode' => '0']);
        });

        $this->gateway()->queryChargeStatus('QR-1', $this->context());

        $this->assertIsArray($captured);
        $this->assertArrayHasKey('password', $captured);
        $this->assertNotSame('secreto', $captured['password']);

        // Se descifra con la misma aes_key: la contraseña no viajó en claro.
        $crypto = new BanecoCrypto(self::AES_KEY);
        $this->assertSame('secreto', $crypto->decrypt((string) $captured['password']));
        $this->assertSame('comercio-1', $captured['username']);
    }

    public function test_un_fallo_de_conexion_es_unreachable_o_ambiguo_nunca_silencio(): void
    {
        Http::fake([
            '*/qrsimple/login' => Http::response(['token' => 'TOKEN', 'responseCode' => '0']),
            '*/qrsimple/status' => fn () => throw new ConnectionException('timeout'),
        ]);

        $this->expectException(AmbiguousOutcome::class);

        $this->gateway()->queryChargeStatus('QR-1', $this->context());
    }

    public function test_desa_bloqueado_en_produccion_no_hace_ninguna_llamada(): void
    {
        Http::fake();

        try {
            $this->gateway()->createQr(
                $this->sampleRequest(),
                $this->context(baseUrl: 'https://qrsimple.desa.baneco.com.bo', production: true),
            );
            $this->fail('Se esperaba el rechazo del ambiente DESA en producción.');
        } catch (InvalidCredentials $exception) {
            $this->assertStringContainsString('DESA', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------

    private function gateway(): BanecoGateway
    {
        return $this->app->make(BanecoGateway::class);
    }

    private function context(
        string $baseUrl = 'https://qrsimple.baneco.com.bo',
        bool $production = false,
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
            ],
            options: ['base_url' => $baseUrl],
        );
    }

    private function sampleRequest(): QrRequest
    {
        return new QrRequest(
            reference: 'TEST-1',
            amount: Money::ofDecimal('150.00'),
            description: 'Consulta',
            expiresAt: new \DateTimeImmutable('+15 minutes'),
            idempotencyKey: '01JTESTULID0000000000000000',
        );
    }

    private function loginCalls(): int
    {
        return collect(Http::recorded())
            ->filter(fn (array $pair): bool => str_contains($pair[0]->url(), 'login'))
            ->count();
    }

    private function totalCalls(): int
    {
        return count(Http::recorded());
    }
}

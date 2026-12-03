<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Walter\Cobros\Baneco\BanecoGateway;
use Walter\Cobros\Baneco\Support\BanecoCrypto;
use Walter\Cobros\Baneco\Tests\TestCase;
use Walter\Cobros\Contracts\CancelsQrCharges;
use Walter\Cobros\Contracts\CreatesQrCharges;
use Walter\Cobros\Contracts\QueriesChargeStatus;
use Walter\Cobros\Data\GatewayContext;
use Walter\Cobros\Enums\ChargeStatus;
use Walter\Cobros\Enums\GatewayCapability;
use Walter\Cobros\Enums\WebhookVerdict;
use Walter\Cobros\Exceptions\Rejected;
use Walter\Cobros\Money;
use Walter\Cobros\Support\GatewayContractTests;

/**
 * Reglas de negocio del driver con el banco falso por HTTP, usando las formas
 * reales de la API Market v1.3.0.
 */
final class BanecoGatewayTest extends TestCase
{
    use GatewayContractTests;

    private const string AES_KEY = '40A318B299F245C2B697176723088629';

    /**
     * PNG 1×1 válido que el banco devuelve en `qrImage` (base64) según la API
     * Market v1.3.0. Es el mismo formato que el fixture `BANECO_QR_PNG` de clinic.
     */
    public const string QR_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    protected function gateway(): BanecoGateway
    {
        return $this->app->make(BanecoGateway::class);
    }

    protected function context(): GatewayContext
    {
        return $this->contextFor();
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function contextFor(
        string $baseUrl = 'https://apimkt.baneco.com.bo/ApiGateway',
        bool $production = false,
        array $extra = [],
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
                ...$extra,
            ],
            options: ['base_url' => $baseUrl],
        );
    }

    /**
     * @param  list<array<string, mixed>>  $statusResponses
     */
    private function fakeBanco(array $statusResponses = []): void
    {
        $calls = 0;

        Http::fake(function (Request $request) use (&$calls, $statusResponses) {
            $url = $request->url();

            if (str_contains($url, 'authenticate')) {
                return Http::response(['responseCode' => 0, 'token' => 'TOKEN']);
            }

            if (str_contains($url, 'cancelQR')) {
                return Http::response(['responseCode' => 0]);
            }

            $response = $statusResponses[$calls] ?? ['responseCode' => 0, 'statusQrCode' => 0];
            $calls++;

            return Http::response($response);
        });
    }

    public function test_declara_las_capacidades_de_qr_estado_anulacion_y_avisos(): void
    {
        $capabilities = $this->gateway()->capabilities();

        $this->assertContains(GatewayCapability::QrCharges->value, $capabilities);
        $this->assertContains(GatewayCapability::ChargeStatus->value, $capabilities);
        $this->assertContains(GatewayCapability::CancelQr->value, $capabilities);
        $this->assertContains(GatewayCapability::Webhooks->value, $capabilities);

        $this->assertInstanceOf(CreatesQrCharges::class, $this->gateway());
        $this->assertInstanceOf(QueriesChargeStatus::class, $this->gateway());
        $this->assertInstanceOf(CancelsQrCharges::class, $this->gateway());
    }

    public function test_el_esquema_incluye_el_secreto_de_avisos_y_la_llave_de_32_caracteres(): void
    {
        $schema = $this->gateway()->credentialSchema();

        $this->assertArrayHasKey('webhook_secret', $schema);
        $this->assertFalse($schema['webhook_secret']['required']);
        $this->assertTrue($schema['webhook_secret']['secret']);

        $this->assertArrayHasKey('aes_key', $schema);
        $this->assertStringContainsString('32 caracteres', (string) $schema['aes_key']['hint']);
    }

    public function test_genera_un_qr_con_el_cuerpo_real_del_banco(): void
    {
        $captured = null;

        Http::fake(function (Request $request) use (&$captured) {
            if (str_contains($request->url(), 'authenticate')) {
                return Http::response(['responseCode' => 0, 'token' => 'TOKEN']);
            }

            $captured = $request->data();

            return Http::response([
                'responseCode' => 0,
                'qrId' => 'QR-123',
                'qrImage' => self::QR_PNG_BASE64,
            ]);
        });

        $result = $this->gateway()->createQr($this->sampleQrRequest(), $this->context());

        $this->assertSame('QR-123', $result->externalId);
        $this->assertSame(ChargeStatus::Pending, $result->status->status);

        // `qrImage` es la imagen PNG: va como data URI, no como payload EMV.
        $this->assertNotNull($result->qrImageUrl);
        $this->assertStringStartsWith('data:image/png;base64,', $result->qrImageUrl);
        $this->assertSame('', $result->qrPayload);

        $decoded = base64_decode(substr($result->qrImageUrl, strlen('data:image/png;base64,')), true);
        $this->assertIsString($decoded);

        $info = getimagesizefromstring($decoded);
        $this->assertIsArray($info);
        $this->assertSame(IMAGETYPE_PNG, $info[2]);
        $this->assertGreaterThan(0, $info[0]);
        $this->assertGreaterThan(0, $info[1]);

        $this->assertIsArray($captured);

        // Campos reales del contrato.
        $this->assertSame('01JTESTULID0000000000000000', $captured['transactionId']);
        $this->assertSame('BOB', $captured['currency']);
        $this->assertSame(150, $captured['amount']);
        $this->assertTrue($captured['singleUse']);
        $this->assertFalse($captured['modifyAmount']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $captured['dueDate']);
        $this->assertSame('001', $captured['branchCode']);

        // `accountCredit` viaja cifrado, nunca en claro.
        $this->assertNotSame('1234567890', $captured['accountCredit']);
        $crypto = new BanecoCrypto(self::AES_KEY);
        $this->assertSame('1234567890', $crypto->decrypt((string) $captured['accountCredit']));

        // Ya no se envían claves inventadas.
        $this->assertArrayNotHasKey('reference', $captured);
        $this->assertArrayNotHasKey('idempotencyKey', $captured);
        $this->assertArrayNotHasKey('callbackUrl', $captured);
    }

    public function test_el_transaction_id_no_cambia_entre_reintentos(): void
    {
        Http::fake([
            '*/api/authentication/authenticate' => Http::response(['responseCode' => 0, 'token' => 'TOKEN']),
            '*/api/qrsimple/generateQR' => Http::response(['responseCode' => 0, 'qrId' => 'QR-1', 'qrImage' => 'x']),
        ]);

        $request = $this->sampleQrRequest();
        $this->gateway()->createQr($request, $this->context());
        $this->gateway()->createQr($request, $this->context());

        $ids = collect(Http::recorded())
            ->filter(fn (array $pair): bool => str_contains($pair[0]->url(), 'generateQR'))
            ->map(fn (array $pair): string => (string) $pair[0]->data()['transactionId'])
            ->unique()
            ->values();

        $this->assertCount(1, $ids, 'El transactionId debe ser estable por intento.');
    }

    public function test_response_code_cero_con_status_qr_code_uno_es_pagado(): void
    {
        $this->fakeBanco([[
            'responseCode' => 0,
            'statusQrCode' => 1,
            'payment' => [[
                'amount' => 150.00,
                'transactionId' => 'TX-9',
                'date' => '2026-12-03',
                'time' => '10:15:00',
            ]],
        ]]);

        $result = $this->gateway()->queryChargeStatus('QR-1', $this->context());

        $this->assertTrue($result->isPaid());
        $this->assertSame(15000, $result->paidAmount?->cents);
        $this->assertNotNull($result->paidAt);
        $this->assertSame('TX-9', $result->bankReference);
    }

    public function test_un_codigo_de_estado_desconocido_queda_en_unknown_sin_texto_del_banco(): void
    {
        $this->fakeBanco([[
            'responseCode' => 0,
            'statusQrCode' => 7,
            'message' => 'RAW BANK TEXT ORA-00001 interno',
        ]]);

        $result = $this->gateway()->queryChargeStatus('QR-1', $this->context());

        $this->assertSame(ChargeStatus::Unknown, $result->status->status);
        $this->assertNull($result->status->message);
    }

    public function test_un_error_de_negocio_nunca_se_lee_como_pagado_ni_como_anulado(): void
    {
        // responseCode 9 en la anulación es un error, no un «anulado».
        Http::fake([
            '*/api/authentication/authenticate' => Http::response(['responseCode' => 0, 'token' => 'TOKEN']),
            '*/api/qrsimple/cancelQR' => Http::response(['responseCode' => 9, 'message' => 'Error de negocio']),
            // Tras el rechazo se consulta el estado: sigue pendiente.
            '*/api/qrsimple/v2/statusQR/*' => Http::response(['responseCode' => 0, 'statusQrCode' => 0]),
        ]);

        try {
            $this->gateway()->cancelQr('QR-1', $this->context());
            $this->fail('Se esperaba un rechazo del banco.');
        } catch (Rejected $exception) {
            $this->assertStringNotContainsString('Error de negocio', $exception->getMessage());
            $this->assertStringContainsString('rechazó', $exception->getMessage());
        }
    }

    public function test_el_estado_9_del_banco_se_interpreta_como_anulado(): void
    {
        $this->fakeBanco([['responseCode' => 0, 'statusQrCode' => 9]]);

        $result = $this->gateway()->queryChargeStatus('QR-1', $this->context());

        $this->assertSame(ChargeStatus::Cancelled, $result->status->status);
    }

    public function test_el_vencimiento_local_no_anula_sin_confirmar_el_9(): void
    {
        // cancelQR responde 0 (aceptado) pero el estado sigue pendiente.
        $this->fakeBanco([
            ['responseCode' => 0, 'statusQrCode' => 0],
        ]);

        try {
            $this->gateway()->cancelQr('QR-1', $this->context());
            $this->fail('La anulación sin estado 9 no debe darse por buena.');
        } catch (Rejected $exception) {
            $this->assertStringContainsString('no confirmó la anulación', $exception->getMessage());
        }
    }

    public function test_la_anulacion_confirmada_con_9_no_lanza(): void
    {
        $this->fakeBanco([['responseCode' => 0, 'statusQrCode' => 9]]);

        $this->gateway()->cancelQr('QR-1', $this->context());

        $this->assertTrue(true, 'La anulación con estado 9 debe completarse.');
    }

    public function test_el_monto_pagado_distinto_se_informa_tal_cual_para_que_el_nucleo_lo_mande_a_revision(): void
    {
        $this->fakeBanco([[
            'responseCode' => 0,
            'statusQrCode' => 1,
            'payment' => [['amount' => 100.00, 'date' => '2026-12-03', 'time' => '10:00:00']],
        ]]);

        $result = $this->gateway()->queryChargeStatus('QR-1', $this->context());

        $this->assertTrue($result->isPaid());
        $this->assertSame(10000, $result->paidAmount?->cents);
        $this->assertNotSame(Money::ofDecimal('150.00')->cents, $result->paidAmount?->cents);
    }

    public function test_un_aviso_sin_firma_solo_pide_consultar_el_estado(): void
    {
        $request = HttpRequest::create('/cobros/webhooks/qrsimple/notifyPaymentQR', 'POST', [
            'qrId' => 'QR-9',
            'status' => '1',
        ]);

        $verification = $this->gateway()->verify($request, $this->context());

        $this->assertSame(WebhookVerdict::UnsignedNeedsPoll, $verification->verdict);
        $this->assertSame('QR-9', $verification->externalId);
        $this->assertNotNull($verification->reason);
    }

    public function test_un_aviso_con_firma_invalida_se_descarta(): void
    {
        $request = HttpRequest::create('/x', 'POST', ['qrId' => 'QR-9'], [], [], [
            'HTTP_X-BANECO-SIGNATURE' => 'firma-que-no-corresponde',
        ]);

        $verification = $this->gateway()->verify($request, $this->contextFor(extra: ['webhook_secret' => 'shh']));

        $this->assertSame(WebhookVerdict::Invalid, $verification->verdict);
    }

    public function test_un_aviso_con_firma_valida_se_acepta_pero_el_nucleo_igual_consulta(): void
    {
        $body = '{"qrId":"QR-9"}';
        $secret = 'shh';

        $request = HttpRequest::create(
            '/x',
            'POST',
            [],
            [],
            [],
            ['HTTP_X-BANECO-SIGNATURE' => hash_hmac('sha256', $body, $secret), 'CONTENT_TYPE' => 'application/json'],
            $body,
        );

        $verification = $this->gateway()->verify($request, $this->contextFor(extra: ['webhook_secret' => $secret]));

        $this->assertSame(WebhookVerdict::Signed, $verification->verdict);
        $this->assertSame('QR-9', $verification->externalId);
    }

    public function test_el_identificador_del_aviso_sale_de_qr_id(): void
    {
        $context = $this->context();

        $this->assertSame('A', $this->gateway()->extractExternalId(
            HttpRequest::create('/x', 'POST', ['qrId' => 'A']),
            $context,
        ));

        $this->assertSame('B', $this->gateway()->extractExternalId(
            HttpRequest::create('/x', 'POST', ['transactionId' => 'B']),
            $context,
        ));

        $this->assertNull($this->gateway()->extractExternalId(HttpRequest::create('/x', 'POST', []), $context));
    }

    public function test_el_mensaje_crudo_del_banco_no_se_expone_ni_queda_en_logs(): void
    {
        Log::spy();

        Http::fake([
            '*/api/authentication/authenticate' => Http::response(['responseCode' => 0, 'token' => 'TOKEN']),
            '*/api/qrsimple/generateQR' => Http::response([
                'responseCode' => 'invalid_branch',
                'message' => 'ERROR ORACLE 1234: PK constraint violated on BANECO.TRX',
            ]),
        ]);

        try {
            $this->gateway()->createQr($this->sampleQrRequest(), $this->context());
            $this->fail('Se esperaba el rechazo del banco.');
        } catch (Rejected $exception) {
            $this->assertStringNotContainsString('ORACLE', $exception->getMessage());
            $this->assertStringNotContainsString('BANECO.TRX', $exception->getMessage());
            // El usuario ve el texto propio del código, no el del banco.
            $this->assertStringContainsString('sucursal', $exception->getMessage());
        }

        // Se registra el fallo, pero sin el texto crudo del banco.
        Log::shouldHaveReceived('warning')
            ->withArgs(function (string $message, array $context): bool {
                $serialized = (string) json_encode($context);

                return $message === 'cobros.baneco.request_failed'
                    && ! str_contains($serialized, 'ORACLE')
                    && ! str_contains($serialized, 'BANECO.TRX');
            })
            ->atLeast()->once();
    }

    public function test_la_fixture_oficial_de_clinic_llena_monto_referencia_y_fecha(): void
    {
        // Fixture portada del PDF v1.3.0 (la que usa clinic en su suite).
        $this->fakeBanco([[
            'responseCode' => 0,
            'statusQrCode' => 1,
            'payment' => [[
                'qrId' => '26082901016246000074',
                'transactionId' => '1236342',
                'paymentDate' => '2021-06-14T00:00:00',
                'paymentTime' => '17:06:29',
                'currency' => 'BOB',
                'amount' => 150.00,
            ]],
        ]]);

        $result = $this->gateway()->queryChargeStatus('26082901016246000074', $this->context());

        $this->assertTrue($result->isPaid());
        $this->assertSame(15000, $result->paidAmount?->cents);
        $this->assertSame('1236342', $result->bankReference);

        // `paymentDate` viene con la hora en cero: la hora real es `paymentTime`.
        $this->assertNotNull($result->paidAt, 'paidAt debe salir de paymentDate/paymentTime.');
        $this->assertSame('2021-06-14 17:06:29', $result->paidAt?->format('Y-m-d H:i:s'));
    }

    public function test_payment_como_objeto_unico_tambien_llena_el_pago(): void
    {
        // La tabla del PDF documenta `payment` como un objeto, no solo lista.
        $this->fakeBanco([[
            'responseCode' => 0,
            'statusQrCode' => 1,
            'payment' => [
                'qrId' => '26082901016246000074',
                'transactionId' => '1236342',
                'paymentDate' => '2021-06-14T00:00:00',
                'paymentTime' => '17:06:29',
                'amount' => 88.50,
            ],
        ]]);

        $result = $this->gateway()->queryChargeStatus('QR-1', $this->context());

        $this->assertTrue($result->isPaid());
        $this->assertSame(8850, $result->paidAmount?->cents);
        $this->assertSame('1236342', $result->bankReference);
        $this->assertNotNull($result->paidAt);
    }

    public function test_payment_vacio_o_ausente_no_rompe_la_consulta_de_estado(): void
    {
        $this->fakeBanco([['responseCode' => 0, 'statusQrCode' => 0]]);

        $result = $this->gateway()->queryChargeStatus('QR-1', $this->context());

        $this->assertFalse($result->isPaid());
        $this->assertNull($result->paidAmount);
        $this->assertNull($result->paidAt);
    }

    public function test_el_aviso_oficial_anida_el_qr_id_en_payment(): void
    {
        // Cuerpo exacto del aviso de Baneco (clinic BanecoQrConnectorTest).
        $request = HttpRequest::create('/x', 'POST', [
            'payment' => [
                'qrId' => '26082901016246000074',
                'transactionId' => '3161056',
                'amount' => 88,
                'senderName' => 'NOMBRECLIENTE 409182',
            ],
        ]);

        $id = $this->gateway()->extractExternalId($request, $this->context());

        // El id es el qrId anidado, nunca el transactionId del banco.
        $this->assertSame('26082901016246000074', $id);
        $this->assertNotSame('3161056', $id);
    }

    public function test_el_aviso_acepta_las_variantes_documentadas_sin_usar_el_transaction_id_anidado(): void
    {
        $context = $this->context();

        $this->assertSame('QR-A', $this->gateway()->extractExternalId(
            HttpRequest::create('/x', 'POST', ['payment' => ['qr_id' => 'QR-A', 'transactionId' => 'TX']]),
            $context,
        ));

        $this->assertSame('QR-B', $this->gateway()->extractExternalId(
            HttpRequest::create('/x', 'POST', ['qrId' => 'QR-B']),
            $context,
        ));

        // Solo con transactionId anidado no hay identificador de QR.
        $this->assertNull($this->gateway()->extractExternalId(
            HttpRequest::create('/x', 'POST', ['payment' => ['transactionId' => 'TX-ONLY']]),
            $context,
        ));
    }

    public function test_cancel_no_lanza_cuando_el_qr_resulto_pagado(): void
    {
        // El banco cobró justo antes de anular: cancel puede fallar, pero el
        // estado dice pagado y el núcleo debe poder aplicar ese pago.
        Http::fake([
            '*/api/authentication/authenticate' => Http::response(['responseCode' => 0, 'token' => 'TOKEN']),
            '*/api/qrsimple/cancelQR' => Http::response(['responseCode' => 1, 'message' => 'QR ya pagado']),
            '*/api/qrsimple/v2/statusQR/*' => Http::response([
                'responseCode' => 0,
                'statusQrCode' => 1,
                'payment' => [['amount' => 150.00, 'paymentDate' => '2026-12-03T00:00:00', 'paymentTime' => '10:00:00']],
            ]),
        ]);

        $this->gateway()->cancelQr('QR-1', $this->context());

        $this->assertTrue(true, 'cancelQr no debe lanzar si el QR está pagado.');
    }

    public function test_cancel_sigue_lanzando_si_el_qr_queda_pendiente(): void
    {
        $this->fakeBanco([['responseCode' => 0, 'statusQrCode' => 0]]);

        $this->expectException(Rejected::class);

        $this->gateway()->cancelQr('QR-1', $this->context());
    }

    public function test_el_health_check_autentica_contra_el_banco_y_no_expone_el_token(): void
    {
        $this->fakeBanco();

        $ok = $this->gateway()->healthCheck($this->context());

        $this->assertTrue($ok->ok);
        $this->assertStringNotContainsString('TOKEN', $ok->message);
        $this->assertStringNotContainsString('TOKEN', json_encode($ok->details) ?: '');

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'authenticate'));
    }

    public function test_el_health_check_detecta_configuracion_invalida_sin_llamar_al_banco(): void
    {
        Http::fake();

        $bad = $this->gateway()->healthCheck($this->contextFor(baseUrl: 'http://inseguro.example'));
        $this->assertFalse($bad->ok);
        $this->assertStringContainsString('HTTPS', $bad->message);

        $desaProduction = $this->gateway()->healthCheck(
            $this->contextFor(baseUrl: 'https://apimktdesa.baneco.com.bo/ApiGateway', production: true),
        );
        $this->assertFalse($desaProduction->ok);

        Http::assertNothingSent();
    }

    public function test_el_health_check_reporta_credenciales_rechazadas_sin_texto_del_banco(): void
    {
        Http::fake([
            '*/authenticate' => Http::response(['responseCode' => 1, 'message' => 'Usuario o clave inválidos'], 401),
        ]);

        $result = $this->gateway()->healthCheck($this->context());

        $this->assertFalse($result->ok);
        $this->assertStringNotContainsString('Usuario o clave inválidos', $result->message);
        $this->assertStringContainsString('rechazó', $result->message);
    }
}

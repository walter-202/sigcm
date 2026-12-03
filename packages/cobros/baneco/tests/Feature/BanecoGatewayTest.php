<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Walter\Cobros\Baneco\BanecoGateway;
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
 * Reglas de negocio del driver, con el banco falso por HTTP.
 *
 * Cubre las correcciones de clinic (CLN-01) que no pueden depender del núcleo:
 * qué hace el driver con cada código del banco y con cada aviso.
 */
final class BanecoGatewayTest extends TestCase
{
    use GatewayContractTests;

    private const string AES_KEY = '000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f';

    protected function gateway(): BanecoGateway
    {
        return $this->app->make(BanecoGateway::class);
    }

    protected function context(): GatewayContext
    {
        return $this->contextFor();
    }

    private function contextFor(
        string $baseUrl = 'https://qrsimple.baneco.com.bo',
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

    private function fakeBanco(array $statusByCall): void
    {
        $calls = 0;

        Http::fake(function (Request $request) use (&$calls, $statusByCall) {
            if (str_contains($request->url(), 'login')) {
                return Http::response(['token' => 'TOKEN', 'responseCode' => '0']);
            }

            $response = $statusByCall[$calls] ?? end($statusByCall);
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

    public function test_genera_un_qr_con_el_monto_sin_float_y_el_branch_code_de_la_sede(): void
    {
        $captured = null;

        Http::fake(function (Request $request) use (&$captured) {
            if (str_contains($request->url(), 'login')) {
                return Http::response(['token' => 'TOKEN']);
            }

            $captured = $request->data();

            return Http::response([
                'responseCode' => '0',
                'qrId' => 'QR-123',
                'qr' => '00020101021243650016COM.BANECO...',
                'qrImageUrl' => 'https://baneco.example/qr/QR-123.png',
                'status' => '0',
            ]);
        });

        $result = $this->gateway()->createQr($this->sampleQrRequest(), $this->context());

        $this->assertSame('QR-123', $result->externalId);
        $this->assertSame('00020101021243650016COM.BANECO...', $result->qrPayload);
        $this->assertSame(ChargeStatus::Pending, $result->status->status);

        // El monto viaja como texto con punto, no como float.
        $this->assertIsArray($captured);
        $this->assertSame('150.00', $captured['amount']);
        $this->assertSame('001', $captured['branchCode']);
        $this->assertSame('1234567890', $captured['accountCredit']);
        $this->assertSame('TEST-1', $captured['reference']);
    }

    public function test_un_codigo_de_estado_desconocido_queda_en_unknown_para_revision(): void
    {
        $this->fakeBanco([['responseCode' => '0', 'status' => '7', 'message' => 'estado no documentado']]);

        $result = $this->gateway()->queryChargeStatus('QR-1', $this->context());

        $this->assertSame(ChargeStatus::Unknown, $result->status->status);
        $this->assertSame('7', $result->status->rawCode);
    }

    public function test_el_estado_9_del_banco_se_interpreta_como_anulado(): void
    {
        $this->fakeBanco([['status' => '9']]);

        $result = $this->gateway()->queryChargeStatus('QR-1', $this->context());

        $this->assertSame(ChargeStatus::Cancelled, $result->status->status);
    }

    public function test_el_vencimiento_local_no_anula_sin_confirmar_el_9(): void
    {
        // El banco responde a la anulación con 0 (sigue pendiente) en vez de 9.
        $this->fakeBanco([
            ['status' => '0'],
            ['responseCode' => '0', 'status' => '0'],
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
        $this->fakeBanco([['responseCode' => '0', 'status' => '9']]);

        $this->gateway()->cancelQr('QR-1', $this->context());

        $this->assertTrue(true, 'La anulación con estado 9 debe completarse.');
    }

    public function test_si_el_banco_dice_pagado_el_estado_es_paid_aunque_el_cobro_local_estuviera_rechazado(): void
    {
        // El driver no decide sobre el cobro local: informa lo que dice el banco.
        $this->fakeBanco([['status' => '1', 'amount' => '150.00', 'paidAt' => '2026-12-03T10:15:00-04:00']]);

        $result = $this->gateway()->queryChargeStatus('QR-1', $this->context());

        $this->assertTrue($result->isPaid());
        $this->assertSame(15000, $result->paidAmount?->cents);
        $this->assertNotNull($result->paidAt);
    }

    public function test_el_monto_pagado_distinto_se_informa_tal_cual_para_que_el_nucleo_lo_mande_a_revision(): void
    {
        $this->fakeBanco([['status' => '1', 'amount' => '100.00']]);

        $result = $this->gateway()->queryChargeStatus('QR-1', $this->context());

        $this->assertTrue($result->isPaid());
        $this->assertSame(10000, $result->paidAmount?->cents);
        // El driver no corrige el monto: el núcleo compara contra el esperado.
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
        // Un aviso «pagado» no se traduce aquí en pago: el núcleo consulta.
        $this->assertNotNull($verification->reason);
    }

    public function test_un_aviso_con_firma_invalida_se_descarta(): void
    {
        $request = HttpRequest::create('/cobros/webhooks/qrsimple/notifyPaymentQR', 'POST', ['qrId' => 'QR-9'], [], [], [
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
            '/cobros/webhooks/qrsimple/notifyPaymentQR',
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

    public function test_el_identificador_del_aviso_sale_de_las_claves_documentadas(): void
    {
        $context = $this->context();

        $casos = [
            ['qrId' => 'A'],
            ['transactionId' => 'B'],
            ['data' => ['qrId' => 'C']],
            ['data' => ['transactionId' => 'D']],
            ['external_id' => 'E'],
        ];

        foreach ($casos as $index => $payload) {
            $expected = ['A', 'B', 'C', 'D', 'E'][$index];
            $request = HttpRequest::create('/x', 'POST', $payload);

            $this->assertSame($expected, $this->gateway()->extractExternalId($request, $context));
        }

        $this->assertNull($this->gateway()->extractExternalId(HttpRequest::create('/x', 'POST', []), $context));
    }

    public function test_el_mensaje_crudo_del_banco_no_se_expone_al_usuario(): void
    {
        Http::fake([
            '*/qrsimple/login' => Http::response(['token' => 'TOKEN']),
            '*/qrsimple/createQr' => Http::response([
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
            $this->assertStringContainsString('sucursal', $exception->getMessage());
        }
    }

    public function test_el_health_check_no_lanza_y_detecta_configuracion_invalida(): void
    {
        $ok = $this->gateway()->healthCheck($this->context());
        $this->assertTrue($ok->ok);

        $bad = $this->gateway()->healthCheck($this->contextFor(baseUrl: 'http://inseguro.example'));
        $this->assertFalse($bad->ok);
        $this->assertStringContainsString('HTTPS', $bad->message);

        $desaProduction = $this->gateway()->healthCheck(
            $this->contextFor(baseUrl: 'https://qrsimple.desa.baneco.com.bo', production: true),
        );
        $this->assertFalse($desaProduction->ok);
    }
}

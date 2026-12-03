<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Walter\Cobros\Baneco\Support\BanecoAmount;
use Walter\Cobros\Baneco\Support\BanecoCrypto;
use Walter\Cobros\Baneco\Support\BanecoEndpoint;
use Walter\Cobros\Baneco\Support\BanecoStatus;
use Walter\Cobros\Data\GatewayContext;
use Walter\Cobros\Enums\ChargeStatus;
use Walter\Cobros\Exceptions\InvalidCredentials;
use Walter\Cobros\Money;

final class BanecoSupportTest extends TestCase
{
    /**
     * Llave oficial del vector del PDF (32 caracteres, sin decodificar).
     */
    private const string OFFICIAL_KEY = '40A318B299F245C2B697176723088629';

    public function test_el_cifrado_reproduce_el_vector_oficial_del_pdf(): void
    {
        $crypto = new BanecoCrypto(self::OFFICIAL_KEY);

        // Vector del PDF de Baneco: la llave son 32 caracteres UTF-8, no hex.
        $this->assertSame('1234', $crypto->decrypt('KJAzqjmwjxIOqVo5J3IH0/7fGmNdzuyszrlqexVSeos='));
    }

    public function test_el_cifrado_ida_y_vuelta_conserva_el_valor_con_iv_aleatorio(): void
    {
        $crypto = new BanecoCrypto(self::OFFICIAL_KEY);

        $payload = $crypto->encrypt('contraseña-del-comercio');

        $this->assertNotSame('contraseña-del-comercio', $payload);
        $this->assertSame('contraseña-del-comercio', $crypto->decrypt($payload));

        // Dos cifrados del mismo texto difieren: el IV es aleatorio.
        $this->assertNotSame($payload, $crypto->encrypt('contraseña-del-comercio'));
    }

    public function test_una_llave_aes_de_longitud_incorrecta_se_rechaza_sin_eco(): void
    {
        try {
            new BanecoCrypto('1234567890123456789012345678901'); // 31
            $this->fail('Se esperaba el rechazo de una llave de 31 caracteres.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('32 caracteres', $exception->getMessage());
            $this->assertStringNotContainsString('1234567890', $exception->getMessage());
        }

        // 64 hex (el formato que usaba la versión anterior) tampoco es válido.
        $this->expectException(InvalidArgumentException::class);
        new BanecoCrypto(str_repeat('ab', 32));
    }

    public function test_el_monto_viaja_como_numero_sin_aritmetica_float(): void
    {
        $this->assertSame(150, BanecoAmount::toBankNumber(Money::ofDecimal('150')));
        $this->assertSame(1234.56, BanecoAmount::toBankNumber(Money::ofDecimal('1234.56')));
        $this->assertSame(0.05, BanecoAmount::toBankNumber(Money::ofDecimal('0.05')));

        // El texto exacto sigue disponible y coincide con el número.
        $this->assertSame('1234.56', BanecoAmount::toBankString(Money::ofDecimal('1234.56')));
        $this->assertSame('150.00', BanecoAmount::toBankString(Money::ofDecimal('150')));
    }

    public function test_el_monto_del_banco_se_interpreta_en_centavos(): void
    {
        $this->assertSame(15000, BanecoAmount::fromBankString('150.00')?->cents);
        $this->assertSame(15000, BanecoAmount::fromBankString(150.0)?->cents);
        $this->assertSame(15000, BanecoAmount::fromBankString(150)?->cents);
        $this->assertSame(15000, BanecoAmount::fromBankString('150,00')?->cents);
        $this->assertSame(123456, BanecoAmount::fromBankString('1.234,56')?->cents);
        $this->assertNull(BanecoAmount::fromBankString('abc'));
        $this->assertNull(BanecoAmount::fromBankString(null));
    }

    public function test_el_estado_sale_solo_de_status_qr_code(): void
    {
        $this->assertSame(ChargeStatus::Pending, BanecoStatus::map('0')->status);
        $this->assertSame(ChargeStatus::Paid, BanecoStatus::map('1')->status);
        $this->assertSame(ChargeStatus::Cancelled, BanecoStatus::map(9)->status);

        $unknown = BanecoStatus::map('7');
        $this->assertSame(ChargeStatus::Unknown, $unknown->status);
        $this->assertSame('7', $unknown->rawCode);
    }

    public function test_response_code_nunca_se_usa_como_estado(): void
    {
        // responseCode 0 + statusQrCode 1 es un pago, no «pendiente».
        $this->assertSame(
            ChargeStatus::Paid,
            BanecoStatus::fromResponse(['responseCode' => 0, 'statusQrCode' => 1])->status,
        );

        // La variante del PDF (statusQRCode) también se acepta.
        $this->assertSame(
            ChargeStatus::Paid,
            BanecoStatus::fromResponse(['responseCode' => 0, 'statusQRCode' => 1])->status,
        );

        // Sin campo de estado, aunque responseCode sea 9, no hay anulación.
        $this->assertSame(
            ChargeStatus::Unknown,
            BanecoStatus::fromResponse(['responseCode' => 9])->status,
        );
    }

    public function test_la_url_debe_ser_https(): void
    {
        $this->expectException(InvalidCredentials::class);

        BanecoEndpoint::resolve($this->context('http://apimkt.baneco.com.bo/ApiGateway'));
    }

    public function test_desa_no_se_permite_en_produccion(): void
    {
        $this->expectException(InvalidCredentials::class);
        $this->expectExceptionMessage('DESA');

        BanecoEndpoint::resolve($this->context('https://apimktdesa.baneco.com.bo/ApiGateway', production: true));
    }

    public function test_desa_si_se_permite_fuera_de_produccion(): void
    {
        $resolved = BanecoEndpoint::resolve(
            $this->context('https://apimktdesa.baneco.com.bo/ApiGateway/', production: false)
        );

        $this->assertSame('https://apimktdesa.baneco.com.bo/ApiGateway', $resolved);
    }

    private function context(string $baseUrl, bool $production = false): GatewayContext
    {
        return new GatewayContext(
            tenantId: 1,
            environment: $production ? 'production' : 'testing',
            credentials: ['aes_key' => self::OFFICIAL_KEY],
            options: ['base_url' => $baseUrl],
        );
    }
}

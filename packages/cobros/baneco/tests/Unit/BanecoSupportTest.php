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
     * Llave del vector de prueba del PDF de QR Simple (32 bytes).
     */
    private const string PDF_AES_KEY = '000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f';

    public function test_el_cifrado_reproduce_el_vector_aes_256_cbc(): void
    {
        $crypto = new BanecoCrypto(self::PDF_AES_KEY);

        // Vector fijo: AES-256-CBC con IV = 0x00..0x0f, PKCS#7 y base64(iv||ct).
        // Si el banco cambia el formato, esta prueba falla antes que la integración.
        $iv = hex2bin('000102030405060708090a0b0c0d0e0f');

        $this->assertSame(
            'AAECAwQFBgcICQoLDA0OD2xXwo1TIJL4CqFmfIToYeaJHG5hdrVx9TAhSVA9S9pk',
            $crypto->encryptWithIv('Snork supasecret!', (string) $iv),
        );
    }

    public function test_el_cifrado_ida_y_vuelta_conserva_el_valor(): void
    {
        $crypto = new BanecoCrypto(self::PDF_AES_KEY);

        $payload = $crypto->encrypt('contraseña-del-comercio');

        $this->assertNotSame('contraseña-del-comercio', $payload);
        $this->assertSame('contraseña-del-comercio', $crypto->decrypt($payload));
    }

    public function test_una_llave_aes_invalida_se_rechaza_al_construir(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new BanecoCrypto('no-es-hexadecimal');
    }

    public function test_el_monto_viaja_sin_float_y_con_punto_decimal(): void
    {
        $this->assertSame('150.00', BanecoAmount::toBankString(Money::ofDecimal('150')));
        $this->assertSame('1234.56', BanecoAmount::toBankString(Money::ofDecimal('1234.56')));
        $this->assertSame('0.05', BanecoAmount::toBankString(Money::ofDecimal('0.05')));
        $this->assertSame('-10.00', BanecoAmount::toBankString(new Money(-1000)));
    }

    public function test_el_monto_del_banco_se_interpreta_en_centavos(): void
    {
        $this->assertSame(15000, BanecoAmount::fromBankString('150.00')?->cents);
        $this->assertSame(15000, BanecoAmount::fromBankString('150,00')?->cents);
        $this->assertSame(123456, BanecoAmount::fromBankString('1.234,56')?->cents);
        $this->assertSame(15000, BanecoAmount::fromBankString('150')?->cents);
        $this->assertNull(BanecoAmount::fromBankString('abc'));
        $this->assertNull(BanecoAmount::fromBankString(null));
    }

    public function test_los_codigos_del_banco_se_mapean_a_los_tres_estados(): void
    {
        $this->assertSame(ChargeStatus::Pending, BanecoStatus::map('0')->status);
        $this->assertSame(ChargeStatus::Paid, BanecoStatus::map('1')->status);
        $this->assertSame(ChargeStatus::Cancelled, BanecoStatus::map(9)->status);

        $unknown = BanecoStatus::map('7');

        $this->assertSame(ChargeStatus::Unknown, $unknown->status);
        $this->assertSame('7', $unknown->rawCode);
        $this->assertFalse($unknown->isKnown());
    }

    public function test_la_url_debe_ser_https(): void
    {
        $this->expectException(InvalidCredentials::class);

        BanecoEndpoint::resolve($this->context('http://baneco.example/api'));
    }

    public function test_desa_no_se_permite_en_produccion(): void
    {
        $this->expectException(InvalidCredentials::class);
        $this->expectExceptionMessage('DESA');

        BanecoEndpoint::resolve($this->context('https://qrsimple.desa.baneco.com.bo', production: true));
    }

    public function test_desa_si_se_permite_fuera_de_produccion(): void
    {
        $resolved = BanecoEndpoint::resolve($this->context('https://qrsimple.desa.baneco.com.bo/', production: false));

        $this->assertSame('https://qrsimple.desa.baneco.com.bo', $resolved);
    }

    private function context(string $baseUrl, bool $production = false): GatewayContext
    {
        return new GatewayContext(
            tenantId: 1,
            environment: $production ? 'production' : 'testing',
            credentials: ['aes_key' => self::PDF_AES_KEY],
            options: ['base_url' => $baseUrl],
        );
    }
}

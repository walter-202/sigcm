<?php

declare(strict_types=1);

namespace Walter\Cobros\Support;

use DateTimeImmutable;
use Walter\Cobros\Contracts\Gateway;
use Walter\Cobros\Data\GatewayContext;
use Walter\Cobros\Data\QrRequest;
use Walter\Cobros\Money;

/**
 * Contrato que todo driver real debe cumplir.
 *
 * Se usa desde los tests del driver (no es una clase de producción):
 *
 *     final class BanecoDriverTest extends TestCase {
 *         use GatewayContractTests;
 *
 *         protected function gateway(): Gateway { … }
 *         protected function context(): GatewayContext { … }
 *     }
 *
 * No incluye aserciones de red: cada driver aporta su cliente falso.
 */
trait GatewayContractTests
{
    abstract protected function gateway(): Gateway;

    abstract protected function context(): GatewayContext;

    protected function sampleQrRequest(): QrRequest
    {
        return new QrRequest(
            reference: 'TEST-1',
            amount: Money::ofDecimal('150.00'),
            description: 'Consulta',
            expiresAt: new DateTimeImmutable('+15 minutes'),
            idempotencyKey: '01JTESTULID0000000000000000',
        );
    }

    public function test_el_driver_implementa_gateway_y_declara_capacidades(): void
    {
        $gateway = $this->gateway();

        $this->assertInstanceOf(Gateway::class, $gateway);
        $this->assertNotSame('', $gateway->name());
        $this->assertNotEmpty($gateway->capabilities());
    }

    public function test_el_driver_expone_un_esquema_de_credenciales_sin_filtraciones(): void
    {
        $schema = $this->gateway()->credentialSchema();

        $this->assertNotEmpty($schema);

        foreach ($schema as $key => $definition) {
            $this->assertArrayHasKey('label', $definition);
            $this->assertArrayHasKey('required', $definition);
            $this->assertArrayHasKey('secret', $definition);
            $this->assertIsBool($definition['secret']);
            $this->assertNotSame('', (string) $key);
        }
    }

    public function test_el_health_check_devuelve_un_resultado_sin_lanzar(): void
    {
        $result = $this->gateway()->healthCheck($this->context());

        $this->assertIsBool($result->ok);
        $this->assertNotSame('', $result->message);
    }
}

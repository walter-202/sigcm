<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use Walter\Cobros\Siat\Exceptions\SiatException;
use Walter\Cobros\Siat\Support\SiatCuf;
use Walter\Cobros\Siat\Tests\TestCase;

final class SiatCufTest extends TestCase
{
    #[Test]
    public function reproduce_el_vector_oficial_de_impuestos_nacionales(): void
    {
        $cuf = SiatCuf::make(
            nit: SiatCuf::OFFICIAL_NIT,
            issuedAt: SiatCuf::OFFICIAL_FECHA,
            sucursal: 0,
            modalidad: 1,
            tipoEmision: 1,
            tipoFactura: 1,
            tipoDocumentoSector: 1,
            numeroFactura: 1,
            puntoVenta: 0,
            codigoControl: SiatCuf::OFFICIAL_CONTROL,
        );

        self::assertSame(SiatCuf::OFFICIAL_CUF, $cuf);
    }

    #[Test]
    public function rechaza_fecha_invalida_o_codigo_de_control_vacio(): void
    {
        $this->expectException(SiatException::class);

        SiatCuf::make(
            nit: 123456789,
            issuedAt: '2026',
            sucursal: 0,
            modalidad: 2,
            tipoEmision: 1,
            tipoFactura: 1,
            tipoDocumentoSector: 17,
            numeroFactura: 1,
            puntoVenta: 0,
            codigoControl: 'CTRL01',
        );
    }
}

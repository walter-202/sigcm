<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Tests\Contract;

use PHPUnit\Framework\Attributes\Test;
use Walter\Cobros\Siat\Exceptions\SiatException;
use Walter\Cobros\Siat\Support\SiatSector17Validation;
use Walter\Cobros\Siat\Tests\TestCase;

/** Prueba explícita con la copia local oficial indicada en README. */
final class SiatSector17SchemaTest extends TestCase
{
    #[Test]
    public function valida_xml_sintetico_y_rechaza_desviaciones_del_xsd_del_sin(): void
    {
        $path = getenv('SIAT_SECTOR_17_XSD');
        self::assertIsString($path, 'Indica SIAT_SECTOR_17_XSD como ruta local del XSD revisado.');
        self::assertTrue(stream_is_local($path) && is_file($path));
        $xsd = file_get_contents($path);
        self::assertIsString($xsd);
        self::assertSame(SiatSector17Validation::XSD_SHA256, hash('sha256', $xsd));
        $xml = SiatSector17Validation::fixture();
        SiatSector17Validation::validate($xml, $xsd);
        foreach ([
            str_replace('<complemento xsi:nil="true"/>', '', $xml),
            str_replace('<codigoDocumentoSector>17', '<codigoDocumentoSector>1', $xml),
            str_replace('<nroQuirofanoSalaOperaciones>1', '<nroQuirofanoSalaOperaciones>0', $xml),
            '<!DOCTYPE facturaComputarizadaHospitalClinica><facturaComputarizadaHospitalClinica/>',
            '',
        ] as $invalid) {
            try {
                SiatSector17Validation::validate($invalid, $xsd);
                self::fail('El validador aceptó un XML inválido.');
            } catch (SiatException $exception) {
                self::assertSame(__('cobros-siat::messages.errors.sector17_xml'), $exception->getMessage());
            }
        }
    }
}

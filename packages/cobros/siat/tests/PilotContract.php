<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Tests;

use DOMDocument;
use DOMElement;
use PHPUnit\Framework\Assert;
use Walter\Cobros\Siat\Support\SiatSector17Validation;

/**
 * SIAT_PILOT_CONTRACT_DIR contiene el XSD del sector 17 y dos WSDL públicos
 * con esquemas autocontenidos, guardados como .xml sin modificar los bytes.
 *
 * @see https://pilotosiatservicios.impuestos.gob.bo/v2/FacturacionCodigos?wsdl=ServicioFacturacionCodigos.wsdl
 * @see https://pilotosiatservicios.impuestos.gob.bo/v2/ServicioFacturacionComputarizada?wsdl=ServicioFacturacion.wsdl
 */
final class PilotContract
{
    public static function validate(string $directory, DOMElement $operation): void
    {
        Assert::assertTrue(stream_is_local($directory) && is_dir($directory));
        [$file, $hash] = match ($operation->localName) {
            'cuis', 'cufd' => ['FacturacionCodigos.xml', 'b110e0ad1589a779339ee2f097d3ff7d8846d7f9bceab9b19647af63a862b59f'],
            'recepcionFactura', 'verificacionEstadoFactura' => ['ServicioFacturacionComputarizada.xml', '78c8823312187793d0df94ce763b7fba6a987e5147084819ed2feee188d48334'],
        };
        $source = file_get_contents($directory.'/'.$file);
        Assert::assertIsString($source);
        Assert::assertSame($hash, hash('sha256', $source));
        $wsdl = new DOMDocument;
        Assert::assertTrue($wsdl->loadXML($source, LIBXML_NONET));
        $schema = $wsdl->getElementsByTagNameNS('http://www.w3.org/2001/XMLSchema', 'schema')->item(0);
        Assert::assertInstanceOf(DOMElement::class, $schema);
        $request = new DOMDocument;
        $request->appendChild($request->importNode($operation, true));
        Assert::assertTrue($request->schemaValidateSource($wsdl->saveXML($schema)));

        if ($operation->localName === 'recepcionFactura') {
            $encoded = $operation->getElementsByTagName('archivo')->item(0)?->textContent;
            Assert::assertIsString($encoded);
            $xml = gzdecode(base64_decode($encoded, true));
            Assert::assertIsString($xml);
            $xsd = file_get_contents($directory.'/facturaComputarizadaHospitalClinica.xsd');
            Assert::assertIsString($xsd);
            SiatSector17Validation::validate($xml, $xsd);
        }
    }
}

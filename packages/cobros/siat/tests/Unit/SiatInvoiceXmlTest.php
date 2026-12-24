<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Tests\Unit;

use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Siat\Data\SiatBuyer;
use Walter\Cobros\Siat\Data\SiatCredentials;
use Walter\Cobros\Siat\Data\SiatHospitalMetadata;
use Walter\Cobros\Siat\Data\SiatInvoiceItem;
use Walter\Cobros\Siat\Enums\SiatSector;
use Walter\Cobros\Siat\Support\SiatInvoiceXml;
use Walter\Cobros\Siat\Tests\TestCase;

final class SiatInvoiceXmlTest extends TestCase
{
    #[Test]
    public function genera_xml_sector_1_compra_venta_con_complemento_de_ci(): void
    {
        $xml = SiatInvoiceXml::build(
            credentials: $this->credentials(SiatSector::CompraVenta),
            sector: SiatSector::CompraVenta,
            buyer: new SiatBuyer(name: 'Ana Perez', documentNumber: '8451234-1A', clientCode: 'P-42'),
            items: [
                new SiatInvoiceItem(description: 'Consulta médica general', unitPriceCents: 15000),
            ],
            invoiceNumber: 12,
            cuf: 'CUF-TEST-001',
            cufd: 'CUFD-TEST-001',
            issuedAt: CarbonImmutable::parse('2026-12-20 10:15:30.250', 'America/La_Paz'),
            issuerAddress: 'Av. Arce 123',
            issuerPhone: '2-2445566',
            paymentMethod: PaymentMethod::Qr,
            usuario: 'caja.central',
        );

        $doc = simplexml_load_string($xml);
        self::assertNotFalse($doc);
        self::assertSame('facturaComputarizadaCompraVenta', $doc->getName());
        self::assertSame('1', (string) $doc->cabecera->codigoDocumentoSector);
        self::assertSame('8451234', (string) $doc->cabecera->numeroDocumento);
        self::assertSame('1A', (string) $doc->cabecera->complemento);
        self::assertSame('150.00', (string) $doc->cabecera->montoTotal);
        self::assertSame('5', (string) $doc->cabecera->codigoMetodoPago);
        self::assertSame('Consulta médica general', (string) $doc->detalle->descripcion);
    }

    #[Test]
    public function genera_xml_sector_17_hospitales_clinicas_sin_phi(): void
    {
        $xml = SiatInvoiceXml::build(
            credentials: $this->credentials(SiatSector::HospitalesClinicas),
            sector: SiatSector::HospitalesClinicas,
            buyer: new SiatBuyer(name: 'Carlos Gomez', documentNumber: '5511223'),
            items: [
                new SiatInvoiceItem(
                    description: 'Atención ambulatoria de cardiología',
                    unitPriceCents: 25000,
                    especialidad: 'Cardiología',
                    especialidadMedico: 'Cardiólogo',
                    nombreApellidoMedico: 'Dra. Laura Rojas',
                    nitDocumentoMedico: '3344556',
                    nroMatriculaMedico: 'MAT-8891',
                ),
            ],
            invoiceNumber: 1,
            cuf: 'CUF-HOSP-001',
            cufd: 'CUFD-HOSP-001',
            issuedAt: CarbonImmutable::parse('2026-12-20 11:00:00.000', 'America/La_Paz'),
            issuerAddress: 'Calle Comercio 400',
            issuerPhone: '70123456',
            paymentMethod: PaymentMethod::Cash,
            usuario: 'recepcion',
            hospitalMetadata: new SiatHospitalMetadata(modalidadServicio: 'CONSULTA EXTERNA'),
        );

        $doc = simplexml_load_string($xml);
        self::assertNotFalse($doc);
        self::assertSame('facturaComputarizadaHospitalClinica', $doc->getName());
        self::assertSame('17', (string) $doc->cabecera->codigoDocumentoSector);
        self::assertSame('CONSULTA EXTERNA', (string) $doc->cabecera->modalidadServicio);
        self::assertSame('Cardiología', (string) $doc->detalle->especialidad);
        self::assertSame('Dra. Laura Rojas', (string) $doc->detalle->nombreApellidoMedico);
        self::assertSame('MAT-8891', (string) $doc->detalle->nroMatriculaMedico);
        self::assertSame('250.00', (string) $doc->cabecera->montoTotal);
    }

    private function credentials(SiatSector $sector): SiatCredentials
    {
        return new SiatCredentials(
            baseUrl: 'https://pilotosiatservicios.impuestos.gob.bo/v2',
            token: 'token-demo-pruebas',
            nit: 1020304050,
            codigoSistema: 'SYS001',
            modalidad: SiatCredentials::MODALIDAD_COMPUTARIZADA,
            ambiente: SiatCredentials::AMBIENTE_PILOTO,
            sucursal: 0,
            puntoVenta: 0,
            razonSocial: 'CLINICA SIGCM SRL',
            municipio: 'LA PAZ',
            actividadEconomica: '862000',
            codigoProductoSin: '86210',
            codigoProducto: 'CONS-01',
            unidadMedida: 58,
            leyenda: 'Ley N° 453: Tienes derecho a recibir información.',
            sector: $sector,
        );
    }
}

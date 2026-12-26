<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Support;

use Carbon\CarbonImmutable;
use DOMDocument;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Siat\Data\SiatBuyer;
use Walter\Cobros\Siat\Data\SiatCredentials;
use Walter\Cobros\Siat\Data\SiatInvoiceItem;
use Walter\Cobros\Siat\Enums\SiatSector;
use Walter\Cobros\Siat\Exceptions\SiatException;

/** Comprobación local de estructura. No acredita homologación ni consulta al SIN. */
final class SiatSector17Validation
{
    // facturaComputarizadaHospitalClinica.xsd sin dependencias, ver procedencia en README.
    public const string XSD_SHA256 = '3700eef32ccfaad353dc076b941d3766a8d6ca7f1951abe10f09d4644e9e3018';

    public static function validate(string $xml, string $xsd): void
    {
        if (hash('sha256', $xsd) !== self::XSD_SHA256) {
            throw new SiatException((string) __('cobros-siat::messages.errors.sector17_schema'));
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument;
            if ($xml === '' || str_contains($xml, "\0") || str_contains($xml, '<!DOCTYPE')
                || ! $document->loadXML($xml, LIBXML_NONET)
                || $document->doctype !== null || ! $document->schemaValidateSource($xsd)) {
                throw new SiatException((string) __('cobros-siat::messages.errors.sector17_xml'));
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** Datos ficticios y deterministas, sin acceso a credenciales ni al transporte SOAP. */
    public static function fixture(): string
    {
        $sector = SiatSector::HospitalesClinicas;
        $issuedAt = CarbonImmutable::parse('2026-01-15 10:00:00', 'America/La_Paz');
        $credentials = new SiatCredentials(
            baseUrl: '', token: '', nit: 123456789, codigoSistema: '',
            modalidad: SiatCredentials::MODALIDAD_COMPUTARIZADA,
            ambiente: SiatCredentials::AMBIENTE_PILOTO,
            sucursal: 0, puntoVenta: 0, razonSocial: 'CENTRO FICTICIO QA',
            municipio: 'LA PAZ', actividadEconomica: '862000',
            codigoProductoSin: '86210', codigoProducto: 'QA-17',
            unidadMedida: 58, leyenda: 'PRUEBA LOCAL SIN VALOR FISCAL', sector: $sector,
        );

        return SiatInvoiceXml::build(
            credentials: $credentials,
            sector: $sector,
            buyer: new SiatBuyer(name: 'CLIENTE FICTICIO', documentNumber: '1111111'),
            items: [new SiatInvoiceItem(
                description: 'Servicio de prueba', unitPriceCents: 10000,
                nroQuirofanoSalaOperaciones: 1, nombreApellidoMedico: 'PROFESIONAL FICTICIO',
                nitDocumentoMedico: '2222222',
            )],
            invoiceNumber: 1,
            cuf: SiatCuf::make(
                $credentials->nit, $issuedAt, $credentials->sucursal, $credentials->modalidad,
                SiatCredentials::EMISION_ONLINE, SiatCredentials::TIPO_FACTURA_CREDITO_FISCAL,
                $sector->value, 1, $credentials->puntoVenta, 'ABCDEF123456789',
            ),
            cufd: 'CUFD-FICTICIO', issuedAt: $issuedAt,
            issuerAddress: 'DIRECCION FICTICIA', issuerPhone: '0',
            paymentMethod: PaymentMethod::Cash, usuario: 'qa',
        );
    }
}

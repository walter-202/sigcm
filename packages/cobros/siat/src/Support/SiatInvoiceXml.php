<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Support;

use Carbon\CarbonInterface;
use DOMDocument;
use DOMElement;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Money;
use Walter\Cobros\Siat\Data\SiatBuyer;
use Walter\Cobros\Siat\Data\SiatCredentials;
use Walter\Cobros\Siat\Data\SiatHospitalMetadata;
use Walter\Cobros\Siat\Data\SiatInvoiceItem;
use Walter\Cobros\Siat\Enums\SiatSector;
use Walter\Cobros\Siat\Exceptions\SiatException;

/**
 * Serializador XML de factura computarizada SIAT (Sector 1 Compra-Venta y Sector 17 Hospitales/Clínicas).
 *
 * Solo serializa información fiscal y administrativa autorizada; nunca incluye
 * diagnósticos, alergias, notas clínicas ni información protegida de salud.
 */
final class SiatInvoiceXml
{
    /**
     * @param  list<SiatInvoiceItem>  $items
     */
    public static function build(
        SiatCredentials $credentials,
        SiatSector $sector,
        SiatBuyer $buyer,
        array $items,
        int $invoiceNumber,
        string $cuf,
        string $cufd,
        CarbonInterface $issuedAt,
        string $issuerAddress,
        string $issuerPhone,
        PaymentMethod $paymentMethod,
        string $usuario,
        ?SiatHospitalMetadata $hospitalMetadata = null,
    ): string {
        if ($items === []) {
            throw new SiatException((string) __('cobros-siat::messages.errors.missing_items'));
        }

        $hospital = $sector === SiatSector::HospitalesClinicas;
        if ($hospital) {
            self::assertHospitalDetails($items, $paymentMethod);
        }

        $totalCents = 0;

        foreach ($items as $item) {
            $totalCents += $item->subTotalCents();
        }

        $totalDecimal = (new Money($totalCents))->toDecimalString();
        [$numeroDocumento, $complemento] = $buyer->resolvedDocument();

        $document = new DOMDocument('1.0', 'UTF-8');
        $document->formatOutput = false;

        $root = $document->createElement($sector->rootElement());
        $root->setAttributeNS(
            'http://www.w3.org/2000/xmlns/',
            'xmlns:xsi',
            'http://www.w3.org/2001/XMLSchema-instance',
        );
        $root->setAttributeNS(
            'http://www.w3.org/2001/XMLSchema-instance',
            'xsi:noNamespaceSchemaLocation',
            $sector->xsdLocation(),
        );
        $document->appendChild($root);

        $cabecera = $document->createElement('cabecera');
        $root->appendChild($cabecera);

        self::append($document, $cabecera, 'nitEmisor', (string) $credentials->nit);
        self::append($document, $cabecera, 'razonSocialEmisor', $credentials->razonSocial);
        self::append($document, $cabecera, 'municipio', $credentials->municipio);
        if ($hospital) {
            self::appendNullable($document, $cabecera, 'telefono', self::digits($issuerPhone) ?: null);
        } else {
            self::append($document, $cabecera, 'telefono', self::digits($issuerPhone) ?: '0');
        }
        self::append($document, $cabecera, 'numeroFactura', (string) $invoiceNumber);
        self::append($document, $cabecera, 'cuf', $cuf);
        self::append($document, $cabecera, 'cufd', $cufd);
        self::append($document, $cabecera, 'codigoSucursal', (string) $credentials->sucursal);
        self::append($document, $cabecera, 'direccion', trim($issuerAddress) !== '' ? trim($issuerAddress) : $credentials->municipio);
        self::append($document, $cabecera, 'codigoPuntoVenta', (string) $credentials->puntoVenta);
        self::append($document, $cabecera, 'fechaEmision', $issuedAt->format('Y-m-d\TH:i:s.v'));
        self::append($document, $cabecera, 'nombreRazonSocial', mb_substr(trim($buyer->name), 0, 240));
        self::append($document, $cabecera, 'codigoTipoDocumentoIdentidad', (string) $buyer->documentTypeCode);
        self::append($document, $cabecera, 'numeroDocumento', $numeroDocumento);

        if ($hospital) {
            self::appendNullable($document, $cabecera, 'complemento', $complemento);
        } elseif ($complemento !== null) {
            self::append($document, $cabecera, 'complemento', $complemento);
        }

        self::append($document, $cabecera, 'codigoCliente', $buyer->resolvedClientCode());

        if ($hospital) {
            $modalidad = ($hospitalMetadata ?? new SiatHospitalMetadata)->modalidadServicio;
            self::append($document, $cabecera, 'modalidadServicio', mb_substr(trim($modalidad), 0, 100));
        }

        self::append($document, $cabecera, 'codigoMetodoPago', (string) SiatPaymentMethodMap::codigo($paymentMethod));
        if ($hospital) {
            self::appendNullable($document, $cabecera, 'numeroTarjeta', null);
        }
        self::append($document, $cabecera, 'montoTotal', $totalDecimal);
        self::append($document, $cabecera, 'montoTotalSujetoIva', $totalDecimal);
        self::append($document, $cabecera, 'codigoMoneda', '1');
        self::append($document, $cabecera, 'tipoCambio', '1');
        self::append($document, $cabecera, 'montoTotalMoneda', $totalDecimal);
        if ($hospital) {
            foreach (['montoGiftCard', 'descuentoAdicional', 'codigoExcepcion', 'cafc'] as $field) {
                self::appendNullable($document, $cabecera, $field, null);
            }
        }
        self::append($document, $cabecera, 'leyenda', $credentials->leyenda);
        self::append($document, $cabecera, 'usuario', mb_substr(trim($usuario) !== '' ? trim($usuario) : 'caja', 0, 60));
        self::append($document, $cabecera, 'codigoDocumentoSector', (string) $sector->value);

        foreach ($items as $item) {
            $detalle = $document->createElement('detalle');
            $root->appendChild($detalle);

            self::append($document, $detalle, 'actividadEconomica', $item->actividadEconomica ?: $credentials->actividadEconomica);
            self::append($document, $detalle, 'codigoProductoSin', $item->codigoProductoSin ?: $credentials->codigoProductoSin);
            self::append($document, $detalle, 'codigoProducto', $item->codigoProducto ?: $credentials->codigoProducto);
            self::append($document, $detalle, 'descripcion', self::sanitizeDescription($item->description));

            if ($hospital) {
                self::appendNullable($document, $detalle, 'especialidad', $item->especialidad);
                self::appendNullable($document, $detalle, 'especialidadDetalle', $item->especialidadDetalle);
                self::append($document, $detalle, 'nroQuirofanoSalaOperaciones', (string) $item->nroQuirofanoSalaOperaciones);
                self::appendNullable($document, $detalle, 'especialidadMedico', $item->especialidadMedico);
                self::append($document, $detalle, 'nombreApellidoMedico', trim((string) $item->nombreApellidoMedico));
                self::append($document, $detalle, 'nitDocumentoMedico', trim((string) $item->nitDocumentoMedico));
                self::appendNullable($document, $detalle, 'nroMatriculaMedico', $item->nroMatriculaMedico);
                self::appendNullable(
                    $document,
                    $detalle,
                    'nroFacturaMedico',
                    $item->nroFacturaMedico !== null ? (string) $item->nroFacturaMedico : null,
                );
            }

            self::append($document, $detalle, 'cantidad', (string) $item->quantity);
            self::append($document, $detalle, 'unidadMedida', (string) ($item->unidadMedida ?? $credentials->unidadMedida));
            self::append($document, $detalle, 'precioUnitario', $item->unitPriceDecimal());
            self::append($document, $detalle, 'montoDescuento', $item->discountDecimal());
            self::append($document, $detalle, 'subTotal', $item->subTotalDecimal());
        }

        $xml = $document->saveXML();

        if (! is_string($xml) || $xml === '') {
            throw new SiatException((string) __('cobros-siat::messages.errors.xml_serialization'));
        }

        return $xml;
    }

    /** @param list<SiatInvoiceItem> $items */
    public static function assertHospitalDetails(array $items, PaymentMethod $method): void
    {
        if ($method === PaymentMethod::Card) {
            throw new SiatException((string) __('cobros-siat::messages.errors.sector17_card'));
        }
        if (count($items) > 500) {
            throw new SiatException((string) __('cobros-siat::messages.errors.sector17_xml'));
        }
        foreach ($items as $item) {
            $name = trim((string) $item->nombreApellidoMedico);
            $id = trim((string) $item->nitDocumentoMedico);
            if (($item->nroQuirofanoSalaOperaciones ?? 0) < 1 || $item->nroQuirofanoSalaOperaciones > 9999
                || $name === '' || mb_strlen($name) > 500 || ! preg_match('/^[0-9]{1,13}$/D', $id) || (int) $id < 1) {
                throw new SiatException((string) __('cobros-siat::messages.errors.sector17_details'));
            }
        }
    }

    private static function sanitizeDescription(string $description): string
    {
        $clean = trim($description);

        if ($clean === '') {
            return (string) __('cobros-siat::messages.generic_service');
        }

        return mb_substr($clean, 0, 250);
    }

    private static function append(DOMDocument $document, DOMElement $parent, string $name, string $value): void
    {
        $element = $document->createElement($name);
        $element->appendChild($document->createTextNode($value));
        $parent->appendChild($element);
    }

    private static function appendNullable(DOMDocument $document, DOMElement $parent, string $name, ?string $value): void
    {
        if ($value === null || trim($value) === '') {
            $element = $document->createElement($name);
            $element->setAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'xsi:nil', 'true');
            $parent->appendChild($element);

            return;
        }

        self::append($document, $parent, $name, trim($value));
    }

    private static function digits(string $value): string
    {
        return preg_replace('/\D+/', '', $value) ?? '';
    }
}

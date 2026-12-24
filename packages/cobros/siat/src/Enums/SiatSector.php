<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Enums;

/**
 * Documento sector soportado por el módulo SIAT.
 */
enum SiatSector: int
{
    case CompraVenta = 1;
    case HospitalesClinicas = 17;

    public function rootElement(): string
    {
        return match ($this) {
            self::CompraVenta => 'facturaComputarizadaCompraVenta',
            self::HospitalesClinicas => 'facturaComputarizadaHospitalClinica',
        };
    }

    public function xsdLocation(): string
    {
        return match ($this) {
            self::CompraVenta => 'facturaComputarizadaCompraVenta.xsd',
            self::HospitalesClinicas => 'facturaComputarizadaHospitalClinica.xsd',
        };
    }

    public function servicePath(): string
    {
        return match ($this) {
            self::CompraVenta => '/ServicioFacturacionCompraVenta',
            self::HospitalesClinicas => '/ServicioFacturacionComputarizada',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::CompraVenta => (string) __('cobros-siat::messages.sector.compra_venta'),
            self::HospitalesClinicas => (string) __('cobros-siat::messages.sector.hospitales_clinicas'),
        };
    }
}

<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Support;

use DateTimeInterface;
use Walter\Cobros\Siat\Exceptions\SiatException;

/**
 * Algoritmo oficial de Generación del Código Único de Factura (CUF) del SIN.
 *
 * Concatenación de 53 dígitos + Módulo 11 + conversión a Base 16 + código de control CUFD.
 */
final class SiatCuf
{
    public const int OFFICIAL_NIT = 123456789;

    public const string OFFICIAL_FECHA = '20190113163721231';

    public const string OFFICIAL_HEX = '8727F63A15F8976591FDDE5B387C5D015A29E06A1';

    public const string OFFICIAL_CONTROL = 'A19E23EF34124CD';

    public const string OFFICIAL_CUF = self::OFFICIAL_HEX.self::OFFICIAL_CONTROL;

    public static function make(
        int $nit,
        DateTimeInterface|string $issuedAt,
        int $sucursal,
        int $modalidad,
        int $tipoEmision,
        int $tipoFactura,
        int $tipoDocumentoSector,
        int $numeroFactura,
        int $puntoVenta,
        string $codigoControl,
    ): string {
        $fecha = $issuedAt instanceof DateTimeInterface
            ? $issuedAt->format('YmdHis').substr($issuedAt->format('v').'000', 0, 3)
            : (preg_replace('/\D+/', '', $issuedAt) ?? '');

        if (strlen($fecha) !== 17) {
            throw new SiatException((string) __('cobros-siat::messages.errors.invalid_cuf_date'));
        }

        $control = strtoupper(trim($codigoControl));

        if ($control === '') {
            throw new SiatException((string) __('cobros-siat::messages.errors.missing_cuf_control'));
        }

        $cadena = sprintf(
            '%013d%s%04d%1d%1d%1d%02d%010d%04d',
            $nit,
            $fecha,
            $sucursal,
            $modalidad,
            $tipoEmision,
            $tipoFactura,
            $tipoDocumentoSector,
            $numeroFactura,
            $puntoVenta,
        );

        $cadena .= self::modulo11($cadena);

        return strtoupper(self::decimalToHex($cadena)).$control;
    }

    public static function modulo11(string $digits): string
    {
        $sum = 0;
        $multiplier = 2;

        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $sum += $multiplier * (int) $digits[$i];
            $multiplier++;

            if ($multiplier > 9) {
                $multiplier = 2;
            }
        }

        $digit = $sum % 11;

        return $digit === 10 ? '1' : (string) $digit;
    }

    /**
     * Conversión a Base 16 del entero representado en la cadena decimal.
     */
    public static function decimalToHex(string $decimal): string
    {
        $decimal = ltrim($decimal, '0');

        if ($decimal === '') {
            return '0';
        }

        $hex = '';

        while ($decimal !== '0') {
            $remainder = 0;
            $quotient = '';
            $length = strlen($decimal);

            for ($i = 0; $i < $length; $i++) {
                $current = $remainder * 10 + (int) $decimal[$i];
                $digit = intdiv($current, 16);
                $remainder = $current % 16;

                if ($quotient !== '' || $digit > 0) {
                    $quotient .= (string) $digit;
                }
            }

            $hex = dechex($remainder).$hex;
            $decimal = $quotient === '' ? '0' : $quotient;
        }

        return strtoupper($hex);
    }
}

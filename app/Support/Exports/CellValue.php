<?php

declare(strict_types=1);

namespace App\Support\Exports;

/**
 * Protección contra inyección de fórmulas para celdas exportadas.
 *
 * `ExportColumn::preventFormulaInjection()` antepone un apóstrofo a todo valor que
 * empiece con `+`, así que un teléfono `+591 71548210` se exporta como
 * `'+591 71548210`. Para columnas de teléfono se usa este helper: deja intacto un
 * teléfono con prefijo internacional válido y protege cualquier valor que empiece
 * con un carácter que una hoja de cálculo interpreta como fórmula.
 */
final class CellValue
{
    /**
     * Teléfono con prefijo internacional: `+`, dígitos, espacios, paréntesis y guiones.
     */
    private const string INTERNATIONAL_PHONE_PATTERN = '/^\+[0-9 ()-]+$/';

    /**
     * Caracteres que una hoja de cálculo interpreta como inicio de fórmula.
     *
     * @var list<string>
     */
    private const array FORMULA_TRIGGERS = ['=', '+', '-', '@', "\t", "\r"];

    public static function phone(?string $value): ?string
    {
        if (($value === null) || ($value === '')) {
            return $value;
        }

        if (preg_match(self::INTERNATIONAL_PHONE_PATTERN, $value) === 1) {
            return $value;
        }

        if (in_array($value[0], self::FORMULA_TRIGGERS, true)) {
            return "'".$value;
        }

        return $value;
    }
}

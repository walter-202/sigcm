<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco\Support;

use Walter\Cobros\Money;

/**
 * Traduce el monto entre el núcleo (centavos) y el formato de Baneco.
 *
 * El banco espera el monto como texto decimal con dos decimales (`"150.00"`)
 * en el campo `amount`. El núcleo maneja centavos enteros, así que la
 * conversión es aritmética de enteros: nunca pasa por `float` ni por
 * `number_format` con coma, que en es-BO rompería el contrato del banco.
 */
final class BanecoAmount
{
    /**
     * Monto para el banco: `150.00`, sin separador de miles y con punto.
     */
    public static function toBankString(Money $money): string
    {
        $cents = $money->cents;
        $sign = $cents < 0 ? '-' : '';
        $absolute = abs($cents);

        $whole = intdiv($absolute, 100);
        $fraction = $absolute % 100;

        return sprintf('%s%d.%02d', $sign, $whole, $fraction);
    }

    /**
     * Centavos de un monto que llega del banco.
     *
     * Acepta `"150.00"`, `"150,00"` y `"150"`. Devuelve `null` si el texto no
     * se puede interpretar, para que el llamador lo mande a revisión en vez de
     * asumir un monto.
     */
    public static function fromBankString(string|int|float|null $amount): ?Money
    {
        if ($amount === null) {
            return null;
        }

        if (is_int($amount)) {
            // El banco podría devolver centavos como entero: se interpreta igual
            // que su formato decimal, no como centavos, para no duplicar el valor.
            return Money::ofDecimal(sprintf('%d.00', $amount));
        }

        $text = trim((string) $amount);

        if ($text === '') {
            return null;
        }

        $text = str_replace([' ', "\u{00A0}"], '', $text);

        // Formato es-BO con coma decimal y punto de miles: 1.234,56
        if (str_contains($text, ',') && str_contains($text, '.')) {
            $text = str_replace('.', '', $text);
            $text = str_replace(',', '.', $text);
        } elseif (str_contains($text, ',')) {
            $text = str_replace(',', '.', $text);
        }

        if (preg_match('/^-?\d+(\.\d{1,2})?$/', $text) !== 1) {
            return null;
        }

        try {
            return Money::ofDecimal($text);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}

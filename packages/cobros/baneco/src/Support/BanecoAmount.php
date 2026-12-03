<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco\Support;

use InvalidArgumentException;
use Walter\Cobros\Money;

/**
 * Traduce el monto entre el núcleo (centavos) y el formato de Baneco.
 *
 * El PDF de QR Simple documenta `amount` como **número** en el JSON:
 * `"amount": 150.00`. En PHP un número JSON es `int` o `float`, así que:
 *
 * - se calculan entero y fracción con aritmética entera (`intdiv`, `%`), nunca
 *   sumando floats;
 * - el único `float` del camino se crea en el borde del cable
 *   ({@see toBankNumber()}) porque `json_encode` no serializa un decimal exacto
 *   de otra forma;
 * - si el monto cabe en enteros exactos (hasta 2^53 centavos por la
 *   representación de JSON) el valor enviado es el mismo que el decimal.
 *
 * Para valores que no caben con exactitud se mantiene el texto decimal, que el
 * banco acepta igual y evita cualquier pérdida.
 */
final class BanecoAmount
{
    /**
     * Máximo de centavos que un `float` de PHP representa exactamente (< 2^53).
     */
    private const int MAX_EXACT_CENTS = 9_007_199_254_740_992;

    /**
     * Monto para el banco como número JSON (`150.0`, `1234.56`).
     *
     * La aritmética previa es entera; el único cast a `float` ocurre aquí, en el
     * límite del cable, con una división por 100 que es exacta en esos rangos.
     */
    public static function toBankNumber(Money $money): float|int|string
    {
        $cents = $money->cents;

        if (abs($cents) > self::MAX_EXACT_CENTS) {
            return self::toBankString($money);
        }

        $whole = intdiv($cents, 100);
        $fraction = $cents % 100;

        // Se compone el número desde sus partes enteras: no se suman floats.
        if ($fraction === 0) {
            return $whole;
        }

        return (float) sprintf('%d.%02d', $whole, abs($fraction));
    }

    /**
     * Monto como texto decimal con punto, sin separador de miles.
     *
     * Alternativa exacta para montos fuera del rango seguro de `float` y para
     * diagnóstico.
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
     * Acepta número JSON (`150.0`, `1234.56`) y texto (`"150.00"`, `"150,00"`,
     * `"1.234,56"`). Devuelve `null` si no se puede interpretar, para que el
     * llamador lo mande a revisión en vez de asumir un monto.
     */
    public static function fromBankString(string|int|float|null $amount): ?Money
    {
        if ($amount === null) {
            return null;
        }

        if (is_int($amount)) {
            return Money::ofDecimal(sprintf('%d.00', $amount));
        }

        if (is_float($amount)) {
            // El banco manda un número con dos decimales: se formatea con punto
            // y se parsea como texto para no arrastrar el binario del float.
            $amount = number_format($amount, 2, '.', '');
        }

        $text = trim($amount);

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
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}

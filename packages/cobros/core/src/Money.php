<?php

declare(strict_types=1);

namespace Walter\Cobros;

use InvalidArgumentException;
use JsonSerializable;
use Stringable;

/**
 * Monto de dinero en centavos, sin floats.
 *
 * La moneda por defecto es BOB porque el módulo de cobros es boliviano; el
 * catálogo de servicios (#37) sigue en NUMERIC, pero entre la app y los bancos
 * el monto viaja siempre como entero de centavos.
 */
final readonly class Money implements JsonSerializable, Stringable
{
    public const string DEFAULT_CURRENCY = 'BOB';

    public const int SCALE = 2;

    /**
     * @param  int  $cents  Monto en centavos (1 BOB = 100 centavos).
     * @param  string  $currency  Código ISO 4217 en mayúsculas.
     */
    public function __construct(
        public int $cents,
        public string $currency = self::DEFAULT_CURRENCY,
    ) {
        $currency = strtoupper(trim($currency));

        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new InvalidArgumentException("Moneda inválida [{$currency}]: se espera un código ISO 4217 de tres letras.");
        }
    }

    /**
     * Construye el monto desde una cadena decimal.
     *
     * Acepta formato es-BO (`150,00`, `1.234,56`) y anglosajón (`150.00`). Si
     * hay ambos separadores, el último es el decimal. Se rechaza cualquier valor
     * que al redondear a centavos cambie el monto.
     *
     * Un `int` se interpreta como **unidades** (BOB) y se multiplica por 100.
     * Los `float` **no** se aceptan: `150.005` ya perdió precisión al llegar
     * como binario y redondearlo en silencio esconde el error. Usa una cadena
     * decimal explícita o construye `new Money($cents)` con centavos.
     */
    public static function ofDecimal(string|int $value, string $currency = self::DEFAULT_CURRENCY): self
    {
        if (is_int($value)) {
            return new self($value * 100, $currency);
        }

        $normalized = self::normalizeDecimalString($value);

        if (! preg_match('/^(-?)(\d+)(?:\.(\d*))?$/', $normalized, $matches)) {
            throw new InvalidArgumentException("Monto inválido [{$value}].");
        }

        $sign = $matches[1] === '-' ? -1 : 1;
        $integer = $matches[2];
        $decimals = $matches[3] ?? '';

        if (strlen($decimals) > self::SCALE && trim(substr($decimals, self::SCALE), '0') !== '') {
            throw new InvalidArgumentException("Monto inválido [{$value}]: tiene más de dos decimales y redondearlo cambiaría el valor.");
        }

        $decimals = substr(str_pad($decimals, self::SCALE, '0'), 0, self::SCALE);

        return new self($sign * ((int) $integer * 100 + (int) $decimals), $currency);
    }

    public static function zero(string $currency = self::DEFAULT_CURRENCY): self
    {
        return new self(0, $currency);
    }

    /**
     * Convierte el monto a decimal exacto con punto, pensado para JSON y APIs.
     */
    public function toDecimalString(): string
    {
        $sign = $this->cents < 0 ? '-' : '';
        $absolute = abs($this->cents);

        return sprintf('%s%d.%02d', $sign, intdiv($absolute, 100), $absolute % 100);
    }

    /**
     * Formato de pantalla: «Bs 150,00».
     */
    public function format(): string
    {
        return self::formatCents($this->cents, $this->currency);
    }

    /**
     * Formato de pantalla a partir de centavos, sin construir el objeto.
     */
    public static function formatCents(int $cents, string $currency = self::DEFAULT_CURRENCY): string
    {
        $sign = $cents < 0 ? '-' : '';
        $absolute = abs($cents);
        $integer = number_format((float) intdiv($absolute, 100), 0, ',', '.');
        $decimals = str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
        $symbol = strtoupper($currency) === self::DEFAULT_CURRENCY ? 'Bs' : strtoupper($currency);

        return "{$sign}{$symbol} {$integer},{$decimals}";
    }

    public function add(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->cents + $other->cents, $this->currency);
    }

    public function subtract(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->cents - $other->cents, $this->currency);
    }

    public function multiply(int $factor): self
    {
        return new self($this->cents * $factor, $this->currency);
    }

    public function isZero(): bool
    {
        return $this->cents === 0;
    }

    public function isNegative(): bool
    {
        return $this->cents < 0;
    }

    public function greaterThan(self $other): bool
    {
        $this->assertSameCurrency($other);

        return $this->cents > $other->cents;
    }

    public function equals(self $other): bool
    {
        return $this->currency === $other->currency && $this->cents === $other->cents;
    }

    /**
     * @return array{cents: int, currency: string}
     */
    public function jsonSerialize(): array
    {
        return ['cents' => $this->cents, 'currency' => $this->currency];
    }

    public function __toString(): string
    {
        return $this->format();
    }

    /**
     * Normaliza separadores a punto decimal sin depender del locale del proceso.
     */
    private static function normalizeDecimalString(string $value): string
    {
        $value = trim(str_replace([' ', "\u{00A0}", "\u{202F}"], '', $value));

        $hasComma = str_contains($value, ',');
        $hasDot = str_contains($value, '.');

        if ($hasComma && $hasDot) {
            $lastComma = strrpos($value, ',');
            $lastDot = strrpos($value, '.');

            // El separador que aparece al final es el decimal.
            return $lastComma > $lastDot
                ? str_replace(',', '.', str_replace('.', '', $value))
                : str_replace(',', '', $value);
        }

        if ($hasComma) {
            return str_replace(',', '.', $value);
        }

        return $value;
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new InvalidArgumentException("No se pueden operar montos en {$this->currency} y {$other->currency}.");
        }
    }
}

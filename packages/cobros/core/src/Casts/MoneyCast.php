<?php

declare(strict_types=1);

namespace Walter\Cobros\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Walter\Cobros\Money;

/**
 * Convierte la columna de centavos a {@see Money} y viceversa.
 *
 * La moneda se toma del atributo `currency` del modelo (BOB por defecto).
 *
 * @implements CastsAttributes<Money, Money>
 */
final class MoneyCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?Money
    {
        if ($value === null) {
            return null;
        }

        return new Money((int) $value, (string) ($attributes['currency'] ?? Money::DEFAULT_CURRENCY));
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value)) {
            return Money::ofDecimal($value, (string) ($attributes['currency'] ?? Money::DEFAULT_CURRENCY))->cents;
        }

        if ($value instanceof Money) {
            return $value->cents;
        }

        throw new \InvalidArgumentException('MoneyCast espera int (centavos), string decimal o una instancia de Money.');
    }
}

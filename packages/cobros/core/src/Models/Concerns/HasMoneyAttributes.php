<?php

declare(strict_types=1);

namespace Walter\Cobros\Models\Concerns;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Walter\Cobros\Money;

/**
 * Accessors `amount` / `paid_amount` sobre las columnas `*_cents`.
 *
 * El paquete guarda centavos en enteros, pero la API pública del modelo habla
 * de {@see Money}. Se hace con accessors y no con un cast porque el nombre del
 * atributo (`amount`) difiere del de la columna (`amount_cents`) y Eloquent
 * aplica los casts sobre el nombre de la columna.
 */
trait HasMoneyAttributes
{
    /**
     * @return Attribute<Money|null, never>
     */
    protected function amount(): Attribute
    {
        return $this->moneyAttribute('amount_cents');
    }

    /**
     * @return Attribute<Money|null, never>
     */
    protected function paidAmount(): Attribute
    {
        return $this->moneyAttribute('paid_amount_cents');
    }

    /**
     * @return Attribute<Money|null, never>
     */
    protected function moneyAttribute(string $column): Attribute
    {
        return Attribute::make(
            get: function () use ($column): ?Money {
                $cents = $this->attributes[$column] ?? null;

                if ($cents === null) {
                    return null;
                }

                return new Money(
                    (int) $cents,
                    (string) ($this->attributes['currency'] ?? Money::DEFAULT_CURRENCY),
                );
            },
        );
    }
}

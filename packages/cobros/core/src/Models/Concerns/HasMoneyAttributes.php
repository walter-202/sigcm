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
 *
 * Ojo: el helper que construye el accessor se llama `buildMoneyAccessor` y no
 * `moneyAttribute` para que Eloquent no lo confunda con un mutador (escanea
 * cualquier método `*Attribute` y lo invoca sin argumentos, lo que rompía
 * `toArray()`).
 */
trait HasMoneyAttributes
{
    /**
     * @return Attribute<Money|null, never>
     */
    protected function amount(): Attribute
    {
        return $this->buildMoneyAccessor('amount_cents');
    }

    /**
     * @return Attribute<Money|null, never>
     */
    protected function paidAmount(): Attribute
    {
        return $this->buildMoneyAccessor('paid_amount_cents');
    }

    /**
     * Construye el accessor de una columna de centavos.
     *
     * **Sin tipo de retorno nativo a propósito**: Eloquent escanea cualquier
     * método con retorno declarado `Attribute` y lo invoca sin argumentos al
     * serializar el modelo, así que tiparlo rompía `toArray()`/`toJson()` con
     * `ArgumentCountError`.
     *
     * @return Attribute<Money|null, never>
     */
    private function buildMoneyAccessor(string $column)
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

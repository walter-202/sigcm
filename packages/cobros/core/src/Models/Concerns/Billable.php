<?php

declare(strict_types=1);

namespace Walter\Cobros\Models\Concerns;

use Illuminate\Database\Eloquent\Relations\MorphMany;
use Walter\Cobros\CobrosServiceProvider;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Money;

/**
 * Añade cobros a un modelo de la app (en sigcm, `Patient`).
 *
 * No importa modelos de sigcm: solo usa los del paquete, que la app puede
 * reemplazar con `CobrosServiceProvider::useModels()`.
 */
trait Billable
{
    /**
     * @return MorphMany<Charge, $this>
     */
    public function charges(): MorphMany
    {
        /** @var class-string<Charge> $chargeModel */
        $chargeModel = CobrosServiceProvider::chargeModel();

        return $this->morphMany($chargeModel, 'payable');
    }

    /**
     * Crea un cobro abierto por un monto, sin cobrarlo todavía.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function charge(
        Money $amount,
        string $concept,
        ?string $reference = null,
        array $metadata = [],
        ?int $tenantId = null,
    ): Charge {
        /** @var class-string<Charge> $chargeModel */
        $chargeModel = CobrosServiceProvider::chargeModel();

        /** @var Charge $charge */
        $charge = new $chargeModel([
            'status' => ChargeState::Open,
            'amount_cents' => $amount->cents,
            'currency' => $amount->currency,
            'concept' => $concept,
            'reference' => $reference,
            'metadata' => $metadata === [] ? null : $metadata,
        ]);

        $charge->payable()->associate($this);

        if ($tenantId !== null) {
            $charge->setAttribute(self::cobrosTenantColumnName(), $tenantId);
        }

        $charge->save();

        return $charge;
    }

    /**
     * Columna del tenant, resuelta desde el modelo de cobro.
     */
    private static function cobrosTenantColumnName(): string
    {
        /** @var string $column */
        $column = config('cobros.tenant.column', 'site_id');

        return $column;
    }
}

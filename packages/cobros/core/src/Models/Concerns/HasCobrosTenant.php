<?php

declare(strict_types=1);

namespace Walter\Cobros\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Walter\Cobros\Support\TenantResolver;

/**
 * Aplica el tenant configurado a las consultas del modelo.
 *
 * El paquete no conoce la noción de sede de la app: `TenantResolver` decide cuál
 * es el tenant actual (en sigcm, `CurrentSite`). Sin resolver registrado, no
 * filtra nada y el modelo se comporta igual que sin el trait.
 */
trait HasCobrosTenant
{
    /**
     * Columna del tenant, configurable (`site_id` en sigcm).
     */
    public static function cobrosTenantColumn(): string
    {
        /** @var string $column */
        $column = config('cobros.tenant.column', 'site_id');

        return $column;
    }

    protected static function bootHasCobrosTenant(): void
    {
        static::addGlobalScope('cobros_tenant', function (Builder $builder): void {
            if (! app()->bound(TenantResolver::class)) {
                return;
            }

            $tenantId = app(TenantResolver::class)->currentId();

            if ($tenantId === null) {
                return;
            }

            $builder->where(
                $builder->getModel()->getTable().'.'.static::cobrosTenantColumn(),
                $tenantId,
            );
        });

        static::creating(function ($model): void {
            $column = static::cobrosTenantColumn();

            if ($model->getAttribute($column) === null && app()->bound(TenantResolver::class)) {
                $tenantId = app(TenantResolver::class)->currentId();

                if ($tenantId !== null) {
                    $model->setAttribute($column, $tenantId);
                }
            }
        });
    }
}

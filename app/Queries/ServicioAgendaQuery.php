<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Service;
use App\Support\Sites\CurrentSite;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Consultas de tarifa y duración sugerida de servicios para el formulario de citas.
 */
final class ServicioAgendaQuery
{
    public function __construct(private readonly CurrentSite $currentSite) {}

    public function priceHint(mixed $serviceId, mixed $siteId): ?string
    {
        if (blank($serviceId)) {
            return null;
        }

        $service = Service::query()->find($serviceId);

        if (! $service instanceof Service) {
            return null;
        }

        $resolvedSiteId = filled($siteId) ? (int) $siteId : $this->currentSite->resolveId();
        $price = $service->priceFor($resolvedSiteId);

        return $price === null
            ? __('servicios.messages.no_price')
            : __('servicios.messages.price_for_site', ['price' => $price->formatted()]);
    }

    public function suggestedEnd(mixed $serviceId, mixed $start): ?string
    {
        if (blank($start) || blank($serviceId)) {
            return null;
        }

        $service = Service::query()->find($serviceId);

        if (! $service instanceof Service) {
            return null;
        }

        try {
            return Carbon::parse((string) $start)
                ->addMinutes($service->effectiveDuration())
                ->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }
}

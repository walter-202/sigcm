<?php

declare(strict_types=1);

namespace App\Actions\Cobros;

use App\Models\Patient;
use App\Models\Service;
use App\Models\ServicePrice;
use App\Support\Sites\CurrentSite;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Walter\Cobros\CobrosServiceProvider;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Models\Charge;

/**
 * Cobro manual desde caja (P0-C).
 *
 * Para una atención que no pasó por la agenda con servicio (consulta directa,
 * trámite, venta): se elige paciente y servicio, se toma el precio **vigente de
 * la sede activa** y queda congelado en el cobro.
 *
 * Exige una sede concreta: en modo «Todas» el precio podría ser el de otra sede,
 * así que se rechaza antes de crear nada.
 */
final class CrearCobroManual
{
    /**
     * Cobro de una consulta sin cita: se anota la consulta en el concepto y la
     * referencia para poder rastrearlo después.
     *
     * @throws InvalidArgumentException
     */
    public function forConsultation(int $patientId, int $serviceId, int $consultationId): Charge
    {
        $charge = $this->execute($patientId, $serviceId);

        $charge->forceFill([
            'reference' => 'CONSULTA-'.$consultationId,
        ])->save();

        return $charge;
    }

    /**
     * @throws InvalidArgumentException
     */
    public function execute(int $patientId, int $serviceId, ?int $siteId = null): Charge
    {
        $siteId ??= app(CurrentSite::class)->resolveId(Auth::user());

        if ($siteId === null) {
            throw new InvalidArgumentException(__('caja.errors.site_required_charge'));
        }

        $patient = Patient::query()->find($patientId);

        if (! $patient instanceof Patient) {
            throw new InvalidArgumentException(__('caja.errors.patient_required'));
        }

        $service = Service::query()->find($serviceId);

        if (! $service instanceof Service || ! (bool) $service->getAttribute('is_active')) {
            throw new InvalidArgumentException(__('caja.errors.service_required'));
        }

        $price = $service->priceFor($siteId, Carbon::today());

        if (! $price instanceof ServicePrice) {
            throw new InvalidArgumentException(__('caja.errors.service_without_price'));
        }

        /** @var class-string<Charge> $chargeModel */
        $chargeModel = CobrosServiceProvider::chargeModel();

        /** @var Charge $charge */
        $charge = new $chargeModel([
            'service_id' => $service->getKey(),
            'service_price_id' => $price->getKey(),
            'site_id' => $siteId,
            'status' => ChargeState::Open,
            'amount_cents' => $price->toMoney()->cents,
            'frozen_price' => $price->price,
            'currency' => $price->toMoney()->currency,
            'concept' => $service->name,
            'reference' => 'MANUAL-'.now()->format('YmdHis'),
        ]);

        $charge->payable()->associate($patient);
        $charge->setAttribute('created_by', Auth::id());
        $charge->save();

        return $charge;
    }
}

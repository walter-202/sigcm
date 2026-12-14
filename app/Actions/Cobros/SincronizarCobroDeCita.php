<?php

declare(strict_types=1);

namespace App\Actions\Cobros;

use App\Models\Appointment;
use App\Models\Patient;
use App\Models\Service;
use App\Models\ServicePrice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Walter\Cobros\CobrosServiceProvider;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Exceptions\ChargeNotPayable;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Money;

/**
 * Crea o recalcula el cobro de una cita con el precio vigente (#38, FIN-02).
 *
 * El precio queda **congelado** en el cobro: si el catálogo cambia después, la
 * cita conserva lo pactado. Si el cobro ya tiene pagos, recalcular está
 * prohibido: hay que anular y volver a cobrar.
 */
final class SincronizarCobroDeCita
{
    /**
     * Crea el cobro si la cita no tiene uno; si lo tiene sin pagos, lo
     * recalcula con el precio vigente.
     *
     * @throws ChargeNotPayable
     */
    public function execute(Appointment $appointment): ?Charge
    {
        return DB::transaction(function () use ($appointment): ?Charge {
            /** @var Appointment $lockedAppointment */
            $lockedAppointment = Appointment::query()
                ->withoutGlobalScopes()
                ->whereKey($appointment->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $service = $this->resolveService($lockedAppointment);

            if (! $service instanceof Service) {
                return null;
            }

            $price = $service->priceFor((int) $lockedAppointment->getAttribute('site_id'), Carbon::today());

            if (! $price instanceof ServicePrice) {
                return null;
            }

            /** @var class-string<Charge> $chargeModel */
            $chargeModel = CobrosServiceProvider::chargeModel();

            /** @var Charge|null $charge */
            $charge = $chargeModel::query()
                ->withoutGlobalScopes()
                ->where('appointment_id', $lockedAppointment->getKey())
                ->lockForUpdate()
                ->first();

            $amount = $price->toMoney();

            if ($charge instanceof Charge) {
                // Un cobro con dinero cobrado **o en vuelo** no se recalcula: el QR
                // o la transferencia vivos quedarían por un importe distinto al que
                // el paciente está pagando (F7).
                if ($this->hasActivePayments($charge)) {
                    throw ChargeNotPayable::because(__('caja.errors.charge_has_payments'));
                }

                // Re-guardar la cita sin tocar el servicio no debe repreciar el
                // cobro abierto con la tarifa de hoy (F7): solo se recalcula si el
                // servicio del cobro es distinto del de la cita.
                if ((int) $charge->getAttribute('service_id') === (int) $service->getKey()) {
                    return $charge;
                }

                $this->refreshCharge($charge, $service, $price, $amount);

                return $charge->refresh();
            }

            return $this->createCharge($lockedAppointment, $service, $price, $amount);
        });
    }

    /**
     * Cobro asociado a la cita, si existe.
     */
    public function chargeFor(Appointment $appointment): ?Charge
    {
        /** @var class-string<Charge> $chargeModel */
        $chargeModel = CobrosServiceProvider::chargeModel();

        /** @var Charge|null $charge */
        $charge = $chargeModel::query()
            ->withoutGlobalScopes()
            ->where('appointment_id', $appointment->getKey())
            ->first();

        return $charge;
    }

    private function createCharge(
        Appointment $appointment,
        Service $service,
        ServicePrice $price,
        Money $amount,
    ): Charge {
        /** @var class-string<Charge> $chargeModel */
        $chargeModel = CobrosServiceProvider::chargeModel();

        /** @var Charge $charge */
        $charge = $chargeModel::query()->create([
            'appointment_id' => $appointment->getKey(),
            'service_id' => $service->getKey(),
            'service_price_id' => $price->getKey(),
            'site_id' => $appointment->getAttribute('site_id'),
            'status' => ChargeState::Open,
            'amount_cents' => $amount->cents,
            'frozen_price' => $price->price,
            'currency' => $amount->currency,
            'concept' => $service->name,
            'reference' => "CITA-{$appointment->getKey()}",
            'created_by' => Auth::id(),
        ]);

        // El cobro pertenece al paciente de la cita; `Billable` da la relación
        // sin acoplar el core al modelo de pacientes.
        /** @var Patient $patient */
        $patient = $appointment->patient;
        $patient->charges()->save($charge);

        return $charge;
    }

    private function refreshCharge(
        Charge $charge,
        Service $service,
        ServicePrice $price,
        Money $amount,
    ): void {
        $charge->forceFill([
            'service_id' => $service->getKey(),
            'service_price_id' => $price->getKey(),
            'amount_cents' => $amount->cents,
            'frozen_price' => $price->price,
            'currency' => $amount->currency,
            'concept' => $service->name,
        ])->save();
    }

    /**
     * ¿El cobro tiene pagos completados o en vuelo (no rechazados)?
     */
    private function hasActivePayments(Charge $charge): bool
    {
        return $charge->payments()
            ->whereIn('status', [
                PaymentStatus::Completed->value,
                PaymentStatus::Processing->value,
                PaymentStatus::PendingVerification->value,
                PaymentStatus::RequiresReview->value,
            ])
            ->exists();
    }

    private function resolveService(Appointment $appointment): ?Service
    {
        $serviceId = $appointment->getAttribute('service_id');

        // Citas históricas o de agenda sin catálogo (#37 puede no estar
        // configurado todavía): no hay cobro, pero la cita se crea igual.
        return $serviceId === null ? null : Service::query()->find($serviceId);
    }
}

<?php

declare(strict_types=1);

namespace App\Actions\Cobros;

use App\Models\Appointment;
use Illuminate\Support\Facades\DB;
use Walter\Cobros\CobrosServiceProvider;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Models\Charge;

/**
 * Anula el cobro de una cita cancelada (#38, FIN-02).
 *
 * No borra nada financiero (los pagos y el cobro tienen `restrictOnDelete`): si
 * ya había dinero, el cobro queda **anulado con saldo a devolver** para que la
 * caja lo muestre como pendiente de devolución.
 */
final class AnularCobroDeCita
{
    public function execute(Appointment $appointment, string $reason): ?Charge
    {
        return DB::transaction(function () use ($appointment, $reason): ?Charge {
            /** @var class-string<Charge> $chargeModel */
            $chargeModel = CobrosServiceProvider::chargeModel();

            /** @var Charge|null $charge */
            $charge = $chargeModel::query()
                ->withoutGlobalScopes()
                ->where('appointment_id', $appointment->getKey())
                ->lockForUpdate()
                ->first();

            if (! $charge instanceof Charge) {
                return null;
            }

            if ($charge->isVoided()) {
                return $charge;
            }

            // Los pagos informados y aún sin verificar no pueden sobrevivir a la
            // anulación: se rechazan con motivo para que nadie los apruebe después.
            $charge->payments()
                ->where('status', PaymentStatus::PendingVerification->value)
                ->update([
                    'status' => PaymentStatus::Rejected->value,
                    'rejected_at' => now(),
                    'rejection_reason' => __('caja.errors.charge_voided_system_reason'),
                ]);

            $refundable = (int) $charge->getAttribute('paid_amount_cents');

            $charge->forceFill([
                'status' => ChargeState::Voided->value,
                'voided_at' => now(),
                'void_reason' => $reason,
                'refund_pending_at' => $refundable > 0 ? now() : null,
                'refund_pending_cents' => $refundable > 0 ? $refundable : null,
            ])->save();

            return $charge->refresh();
        });
    }
}

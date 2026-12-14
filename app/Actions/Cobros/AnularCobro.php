<?php

declare(strict_types=1);

namespace App\Actions\Cobros;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Models\Charge;

/**
 * Anula un cobro abierto sin atención asociada (P0-C / F6).
 *
 * Cubre los cobros manuales («Nuevo cobro») y los de consulta directa
 * (`CONSULTA-{id}`), que no pasan por `AnularCobroDeCita` porque no tienen cita.
 * Exige motivo, deja la huella en el propio cobro (estado, fecha y motivo) y
 * **rechaza** pagos en vuelo para que nadie los apruebe después. Un cobro con
 * pagos completados no se anula desde aquí: eso es una devolución.
 */
final class AnularCobro
{
    /**
     * @throws InvalidArgumentException
     */
    public function execute(Charge $charge, string $reason): Charge
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException(__('caja.errors.void_reason_required'));
        }

        return DB::transaction(function () use ($charge, $reason): Charge {
            /** @var Charge $locked */
            $locked = $charge->newQuery()
                ->withoutGlobalScopes()
                ->whereKey($charge->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->isVoided()) {
                return $locked;
            }

            if (! $locked->isOpen()) {
                throw new InvalidArgumentException(__('caja.errors.only_open_charges_can_be_voided'));
            }

            $hasMoney = $locked->payments()
                ->whereIn('status', [
                    PaymentStatus::Completed->value,
                    PaymentStatus::PendingVerification->value,
                    PaymentStatus::Processing->value,
                    PaymentStatus::RequiresReview->value,
                ])
                ->exists();

            if ($hasMoney) {
                throw new InvalidArgumentException(__('caja.errors.charge_with_payments_cannot_be_voided'));
            }

            $locked->forceFill([
                'status' => ChargeState::Voided->value,
                'voided_at' => now(),
                'void_reason' => $reason,
                'metadata' => [
                    ...((array) $locked->getAttribute('metadata')),
                    'voided_by' => Auth::id(),
                    'voided_reason' => $reason,
                ],
            ])->save();

            return $locked->refresh();
        });
    }
}

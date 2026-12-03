<?php

declare(strict_types=1);

namespace App\Actions\Cobros;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Models\Payment;
use Walter\Cobros\Money;

/**
 * Verifica o rechaza un pago informado (#39, FIN-03).
 *
 * Quien verifica ve el comprobante en el modal; rechazar exige motivo. Aprobar
 * aplica el monto al cobro (pagado o pagado parcial). Un pago pendiente de
 * verificación no cancela la reserva: solo cambia su propio estado.
 */
final class VerificarPago
{
    public function __construct(private readonly RegistrarPagoManual $registrar) {}

    /**
     * @throws InvalidArgumentException
     */
    public function approve(Payment $payment, ?int $verifiedBy = null): Payment
    {
        if ((string) $payment->getAttribute('status') !== 'pending_verification') {
            throw new InvalidArgumentException(__('caja.errors.payment_not_pending'));
        }

        $charge = $payment->charge;

        if (! $charge instanceof Charge) {
            throw new RuntimeException('El pago no tiene cobro asociado.');
        }

        return DB::transaction(function () use ($payment, $charge, $verifiedBy): Payment {
            $payment->forceFill([
                'status' => 'completed',
                'completed_at' => now(),
                'verified_by' => $verifiedBy,
                'verified_at' => now(),
            ])->save();

            $this->registrar->applyCompletedPayment(
                $charge,
                $payment,
                new Money((int) $payment->getAttribute('amount_cents'), (string) $payment->getAttribute('currency')),
            );

            return $payment->refresh();
        });
    }

    /**
     * @throws InvalidArgumentException
     */
    public function reject(Payment $payment, string $reason, ?int $verifiedBy = null): Payment
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException(__('caja.errors.rejection_reason_required'));
        }

        if ((string) $payment->getAttribute('status') !== 'pending_verification') {
            throw new InvalidArgumentException(__('caja.errors.payment_not_pending'));
        }

        $payment->forceFill([
            'status' => 'rejected',
            'rejected_at' => now(),
            'rejection_reason' => $reason,
            'verified_by' => $verifiedBy,
            'verified_at' => now(),
        ])->save();

        return $payment->refresh();
    }
}

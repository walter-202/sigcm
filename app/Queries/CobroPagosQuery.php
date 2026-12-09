<?php

declare(strict_types=1);

namespace App\Queries;

use Illuminate\Database\Eloquent\Collection;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Models\Payment;

/**
 * Consultas de lectura y elegibilidad sobre los pagos de un cobro.
 */
final class CobroPagosQuery
{
    public function canRegisterPayment(Charge $charge): bool
    {
        $refundPending = method_exists($charge, 'isRefundPending') && $charge->isRefundPending();

        if ($charge->isPaid() || $charge->isVoided() || $refundPending) {
            return false;
        }

        $pendingCents = (int) $charge->payments()
            ->where('status', PaymentStatus::PendingVerification->value)
            ->sum('amount_cents');

        return $pendingCents < $charge->balance()->cents;
    }

    /**
     * @return array<int, string>
     */
    public function pendingOptions(Charge $charge): array
    {
        return $charge->payments()
            ->where('status', PaymentStatus::PendingVerification->value)
            ->get()
            ->mapWithKeys(static fn (Payment $payment): array => [
                $payment->id => '#'.$payment->id.' · '.$payment->amount->format().' · '.(string) $payment->getAttribute('reference'),
            ])
            ->all();
    }

    public function singlePendingPaymentId(Charge $charge): ?int
    {
        $pending = $this->pendingOptions($charge);

        return count($pending) === 1 ? (int) array_key_first($pending) : null;
    }

    public function findForCharge(Charge $charge, int $paymentId): ?Payment
    {
        $payment = $charge->payments()->whereKey($paymentId)->first();

        return $payment instanceof Payment ? $payment : null;
    }

    /**
     * @return Collection<int, Payment>
     */
    public function orderedPayments(Charge $charge): Collection
    {
        return $charge->payments()->orderBy('id')->get();
    }
}

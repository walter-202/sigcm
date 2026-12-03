<?php

declare(strict_types=1);

namespace App\Actions\Cobros;

use App\Models\CashSession;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Walter\Cobros\CobrosServiceProvider;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Models\Payment;
use Walter\Cobros\Money;

/**
 * Registra un pago manual (#39, FIN-03).
 *
 * El pago nace `pending_verification` cuando hay comprobante (transferencia,
 * tarjeta, voucher) y `completed` en efectivo, porque el cajero ya tiene el
 * dinero. El efectivo exige una caja abierta del usuario y la sede.
 *
 * Un pago informado y pendiente de verificar **no** altera la reserva ni marca
 * el cobro como pagado: eso ocurre al verificar.
 */
final class RegistrarPagoManual
{
    /**
     * @param  array<string, mixed>  $metadata
     *
     * @throws InvalidArgumentException
     */
    public function execute(
        Charge $charge,
        Money $amount,
        PaymentMethod $method,
        ?string $reference = null,
        ?string $receiptPath = null,
        ?CashSession $cashSession = null,
        array $metadata = [],
    ): Payment {
        $this->assertMethodRules($method, $reference);

        if ($method === PaymentMethod::Cash) {
            $cashSession ??= $this->requireOpenCashSession($charge);
        }

        /** @var class-string<Payment> $paymentModel */
        $paymentModel = CobrosServiceProvider::paymentModel();

        $needsVerification = $method !== PaymentMethod::Cash && $receiptPath !== null;

        /** @var Payment $payment */
        $payment = $paymentModel::query()->create([
            'charge_id' => $charge->getKey(),
            'cash_session_id' => $cashSession?->getKey(),
            'site_id' => $charge->getAttribute('site_id'),
            'status' => $needsVerification ? 'pending_verification' : 'completed',
            'method' => $method,
            'currency' => $amount->currency,
            'amount_cents' => $amount->cents,
            'reference' => $reference,
            'receipt_path' => $receiptPath,
            'metadata' => $metadata === [] ? null : $metadata,
            'completed_at' => $needsVerification ? null : now(),
        ]);

        if (! $needsVerification) {
            $this->applyCompletedPayment($charge, $payment, $amount);
        }

        return $payment;
    }

    /**
     * Aplica un pago completado al cobro (usado también al verificar).
     */
    public function applyCompletedPayment(Charge $charge, Payment $payment, Money $amount): void
    {
        if ($amount->greaterThan($charge->balance())) {
            $payment->forceFill([
                'status' => 'requires_review',
                'review_reason' => __('cobros::messages.review.overpayment'),
            ])->save();

            return;
        }

        $charge->applyPaidAmount($amount);
    }

    /**
     * Exige caja abierta para el efectivo; si no hay, no registra nada.
     */
    private function requireOpenCashSession(Charge $charge): CashSession
    {
        $userId = (int) Auth::id();
        $siteId = (int) $charge->getAttribute('site_id');

        $session = CashSession::openFor($userId, $siteId);

        if (! $session instanceof CashSession) {
            throw new InvalidArgumentException(__('caja.errors.cash_session_required'));
        }

        return $session;
    }

    private function assertMethodRules(PaymentMethod $method, ?string $reference): void
    {
        if ($method->requiresReference() && blank($reference)) {
            throw new InvalidArgumentException(__('caja.errors.reference_required'));
        }
    }
}

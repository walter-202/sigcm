<?php

declare(strict_types=1);

namespace App\Actions\Cobros;

use App\Models\CashSession;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Walter\Cobros\CobrosServiceProvider;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Enums\PaymentStatus;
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
        $this->assertMethodRules($method, $reference, $receiptPath);
        $this->assertPositiveAmount($amount);
        $this->assertChargeAcceptsPayment($charge);

        if ($method === PaymentMethod::Cash) {
            $cashSession ??= $this->requireOpenCashSession($charge);
        }

        /** @var class-string<Payment> $paymentModel */
        $paymentModel = CobrosServiceProvider::paymentModel();

        // Todo pago que no es efectivo espera verificación, con o sin
        // comprobante: nadie puede autoaprobarse una transferencia.
        $needsVerification = $method !== PaymentMethod::Cash;

        /** @var Payment $payment */
        $payment = $paymentModel::query()->create([
            'charge_id' => $charge->getKey(),
            'cash_session_id' => $cashSession?->getKey(),
            'site_id' => $charge->getAttribute('site_id'),
            'status' => $needsVerification ? PaymentStatus::PendingVerification : PaymentStatus::Completed,
            'method' => $method,
            'currency' => $amount->currency,
            'amount_cents' => $amount->cents,
            'reference' => $reference,
            'receipt_path' => $receiptPath,
            'receipt_disk' => $receiptPath === null ? null : 'local',
            'registered_by' => Auth::id(),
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

    private function assertMethodRules(PaymentMethod $method, ?string $reference, ?string $receiptPath): void
    {
        if ($method === PaymentMethod::Cash) {
            return;
        }

        if (blank($reference)) {
            throw new InvalidArgumentException(__('caja.errors.reference_required'));
        }

        if (blank($receiptPath)) {
            throw new InvalidArgumentException(__('caja.errors.receipt_required'));
        }
    }

    private function assertPositiveAmount(Money $amount): void
    {
        if ($amount->cents <= 0) {
            throw new InvalidArgumentException(__('caja.errors.amount_must_be_positive'));
        }
    }

    /**
     * Un cobro anulado no admite pagos nuevos.
     */
    private function assertChargeAcceptsPayment(Charge $charge): void
    {
        if ($charge->isVoided()) {
            throw new InvalidArgumentException(__('caja.errors.charge_voided'));
        }
    }
}

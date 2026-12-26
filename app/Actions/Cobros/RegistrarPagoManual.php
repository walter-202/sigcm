<?php

declare(strict_types=1);

namespace App\Actions\Cobros;

use App\Events\Cobros\PaymentPendingVerification;
use App\Models\CashSession;
use App\Support\Cobros\ReceiptNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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

        // Todo pago que no es efectivo espera verificación, con o sin
        // comprobante: nadie puede autoaprobarse una transferencia.
        $needsVerification = $method !== PaymentMethod::Cash;

        /** @var array{charge: Charge, payment: Payment} $created */
        $created = DB::transaction(function () use (
            $charge,
            $amount,
            $method,
            $reference,
            $receiptPath,
            $cashSession,
            $metadata,
            $needsVerification,
        ): array {
            /** @var Charge $lockedCharge */
            $lockedCharge = $charge->newQuery()
                ->withoutGlobalScopes()
                ->whereKey($charge->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertChargeAcceptsPayment($lockedCharge);
            $this->assertReferenceIsFree($lockedCharge, $method, $reference, $receiptPath);

            $lockedSession = $method === PaymentMethod::Cash
                ? $this->requireOpenCashSession($lockedCharge, $cashSession)
                : null;

            /** @var class-string<Payment> $paymentModel */
            $paymentModel = CobrosServiceProvider::paymentModel();

            try {
                /** @var Payment $payment */
                $payment = $paymentModel::query()->create([
                    'charge_id' => $lockedCharge->getKey(),
                    'cash_session_id' => $lockedSession?->getKey(),
                    'site_id' => $lockedCharge->getAttribute('site_id'),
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
            } catch (UniqueConstraintViolationException) {
                // Carrera entre la comprobación y el insert: el índice único
                // parcial gana y se traduce al mismo error de negocio.
                $this->deleteReceipt($receiptPath);

                throw new InvalidArgumentException(__('caja.errors.duplicate_reference'));
            }

            if (! $needsVerification) {
                $this->applyCompletedPayment($lockedCharge, $payment, $amount);
            }

            return [
                'charge' => $lockedCharge->refresh(),
                'payment' => $payment->refresh(),
            ];
        });

        if ($needsVerification) {
            // Un pago pendiente no dispara `PaymentCompleted` (todavía no hay dinero
            // confirmado), pero quien verifica necesita enterarse: se emite un evento
            // propio para el aviso de la campana.
            PaymentPendingVerification::dispatch($created['charge'], $created['payment']);
        }

        return $created['payment'];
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

        // El saldo del cobro bloqueado refleja el orden de aprobación incluso
        // cuando dos pagos se completan en el mismo segundo en orden inverso.
        ReceiptNumber::assignIfCompleted($payment->refresh(), $charge->refresh()->balance()->cents);
    }

    /**
     * Exige y bloquea una caja abierta para el efectivo; si está cerrada o no hay, rechaza.
     */
    private function requireOpenCashSession(Charge $charge, ?CashSession $cashSession = null): CashSession
    {
        if ($cashSession instanceof CashSession) {
            $locked = CashSession::query()
                ->withoutGlobalScopes()
                ->whereKey($cashSession->getKey())
                ->lockForUpdate()
                ->first();

            if (! $locked instanceof CashSession || $locked->isClosed()) {
                throw new InvalidArgumentException(__('caja.errors.session_closed'));
            }

            return $locked;
        }

        $userId = (int) Auth::id();
        $siteId = (int) $charge->getAttribute('site_id');

        $session = CashSession::query()
            ->withoutGlobalScopes()
            ->open()
            ->where('user_id', $userId)
            ->where('site_id', $siteId)
            ->lockForUpdate()
            ->first();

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

    /**
     * Una referencia no efectivo es un comprobante: no puede repetirse en la
     * misma sede y método. Se compara sin espacios ni mayúsculas, igual que el
     * índice único.
     */
    private function assertReferenceIsFree(Charge $charge, PaymentMethod $method, ?string $reference, ?string $receiptPath): void
    {
        if ($method === PaymentMethod::Cash || blank($reference)) {
            return;
        }

        /** @var class-string<Payment> $paymentModel */
        $paymentModel = CobrosServiceProvider::paymentModel();

        $exists = $paymentModel::query()
            ->withoutGlobalScopes()
            ->where('site_id', $charge->getAttribute('site_id'))
            ->where('method', $method->value)
            ->whereRaw('UPPER(TRIM(reference)) = ?', [mb_strtoupper(trim($reference))])
            ->exists();

        if ($exists) {
            // No se deja el archivo huérfano cuando el pago no se crea.
            $this->deleteReceipt($receiptPath);

            throw new InvalidArgumentException(__('caja.errors.duplicate_reference'));
        }
    }

    /**
     * Borra el comprobante subido cuando el pago no llega a crearse.
     */
    private function deleteReceipt(?string $receiptPath): void
    {
        if ($receiptPath === null || $receiptPath === '') {
            return;
        }

        Storage::disk('local')->delete($receiptPath);
    }

    private function assertPositiveAmount(Money $amount): void
    {
        if ($amount->cents <= 0) {
            throw new InvalidArgumentException(__('caja.errors.amount_must_be_positive'));
        }
    }

    /**
     * Un cobro anulado, pagado o con devolución pendiente no admite pagos nuevos.
     */
    private function assertChargeAcceptsPayment(Charge $charge): void
    {
        if ($charge->isVoided()) {
            throw new InvalidArgumentException(__('caja.errors.charge_voided'));
        }

        if ($charge->isPaid()) {
            throw new InvalidArgumentException(__('caja.errors.charge_already_paid'));
        }

        if (method_exists($charge, 'isRefundPending') && $charge->isRefundPending()) {
            throw new InvalidArgumentException(__('caja.errors.charge_refund_pending'));
        }
    }
}

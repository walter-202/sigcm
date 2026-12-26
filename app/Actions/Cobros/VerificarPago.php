<?php

declare(strict_types=1);

namespace App\Actions\Cobros;

use App\Models\User;
use App\Notifications\Cobros\PaymentVerificationResultNotification;
use App\Support\Settings\SettingsReader;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Models\Payment;
use Walter\Cobros\Money;

/**
 * Verifica o rechaza un pago informado (#39, FIN-03).
 *
 * - Solo un pago `pending_verification` se puede verificar o rechazar, y el
 *   chequeo se hace **dentro** de la transacción con `lockForUpdate()`, así dos
 *   personas no aplican el mismo pago dos veces.
 * - Un cobro anulado no se resucita: el pago pasa a revisión y se avisa.
 * - Rechazar exige motivo.
 */
final class VerificarPago
{
    public function __construct(private readonly RegistrarPagoManual $registrar) {}

    /**
     * @throws InvalidArgumentException
     */
    public function approve(Payment $payment, ?int $verifiedBy = null): Payment
    {
        $voidedCharge = false;

        $result = DB::transaction(function () use ($payment, $verifiedBy, &$voidedCharge): Payment {
            // Igual que al anular una cita, primero el cobro y luego el pago.
            // Dos abonos distintos comparten saldo aunque no compartan fila de pago.
            $charge = $payment->charge()->lockForUpdate()->first();
            $locked = $this->lockPending($payment);

            if (! $charge instanceof Charge || (string) $charge->getKey() !== (string) $locked->getAttribute('charge_id')) {
                throw new RuntimeException('El pago no tiene cobro asociado.');
            }

            if ($charge->isVoided()) {
                // Se guarda bajo los dos bloqueos. La excepción se lanza tras confirmar.
                $voidedCharge = true;
                $locked->forceFill([
                    'status' => PaymentStatus::RequiresReview,
                    'review_reason' => __('caja.errors.charge_voided_verification'),
                    'verified_by' => $verifiedBy,
                    'verified_at' => now(),
                ])->save();

                return $locked;
            }

            $locked->forceFill([
                'status' => PaymentStatus::Completed,
                'completed_at' => now(),
                'verified_by' => $verifiedBy,
                'verified_at' => now(),
            ])->save();

            $this->registrar->applyCompletedPayment(
                $charge,
                $locked,
                new Money((int) $locked->getAttribute('amount_cents'), (string) $locked->getAttribute('currency')),
            );

            return $locked->refresh();
        });

        if ($voidedCharge) {
            throw new InvalidArgumentException(__('caja.errors.charge_voided_verification'));
        }

        $this->notifyRegisteredBy($result, $result->status === PaymentStatus::RequiresReview
            ? PaymentVerificationResultNotification::REQUIRES_REVIEW
            : PaymentVerificationResultNotification::VERIFIED);

        return $result;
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

        return DB::transaction(function () use ($payment, $reason, $verifiedBy): Payment {
            $locked = $this->lockPending($payment);

            $locked->forceFill([
                'status' => PaymentStatus::Rejected,
                'rejected_at' => now(),
                'rejection_reason' => $reason,
                'verified_by' => $verifiedBy,
                'verified_at' => now(),
            ])->save();

            $this->notifyRegisteredBy($locked->refresh(), 'rejected', $reason);

            return $locked->refresh();
        });
    }

    /**
     * Avisa a quien registró el pago de que ya se resolvió.
     *
     * Sin esto, recepción se enteraba del resultado solo si volvía a abrir la
     * ficha del cobro. La notificación es en la base de datos.
     */
    private function notifyRegisteredBy(Payment $payment, string $result, ?string $reason = null): void
    {
        if (! app(SettingsReader::class)->databaseNotificationsEnabled()) {
            return;
        }

        $registeredBy = $payment->getAttribute('registered_by');

        if ($registeredBy === null) {
            return;
        }

        /** @var User|null $user */
        $user = User::query()->whereKey((int) $registeredBy)->first();

        if (! $user instanceof User || ! (bool) $user->getAttribute('is_active')) {
            return;
        }

        $user->notify(new PaymentVerificationResultNotification($payment, $result, $reason));
    }

    /**
     * Bloquea el pago y confirma que sigue pendiente de verificación.
     *
     * @throws InvalidArgumentException
     */
    private function lockPending(Payment $payment): Payment
    {
        $locked = $payment->newQuery()
            ->withoutGlobalScopes()
            ->whereKey($payment->getKey())
            ->lockForUpdate()
            ->first();

        if (! $locked instanceof Payment) {
            throw new InvalidArgumentException(__('caja.errors.payment_not_pending'));
        }

        if ($locked->status !== PaymentStatus::PendingVerification) {
            throw new InvalidArgumentException(__('caja.errors.payment_not_pending'));
        }

        return $locked;
    }
}

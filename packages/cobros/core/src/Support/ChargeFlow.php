<?php

declare(strict_types=1);

namespace Walter\Cobros\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;
use Walter\Cobros\CobrosServiceProvider;
use Walter\Cobros\Contracts\CancelsQrCharges;
use Walter\Cobros\Contracts\CreatesQrCharges;
use Walter\Cobros\Contracts\QueriesChargeStatus;
use Walter\Cobros\Data\ChargeStatusResult;
use Walter\Cobros\Data\GatewayContext;
use Walter\Cobros\Data\QrRequest;
use Walter\Cobros\Data\QrResult;
use Walter\Cobros\Enums\ChargeStatus;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Events\ChargeCreated;
use Walter\Cobros\Events\ChargePaid;
use Walter\Cobros\Events\LatePaymentReceived;
use Walter\Cobros\Events\PaymentCompleted;
use Walter\Cobros\Events\PaymentNeedsReview;
use Walter\Cobros\Events\PaymentRejected;
use Walter\Cobros\Exceptions\AmbiguousOutcome;
use Walter\Cobros\Exceptions\AuthFailed;
use Walter\Cobros\Exceptions\CobrosException;
use Walter\Cobros\Exceptions\OutsideBusinessHours;
use Walter\Cobros\Exceptions\Rejected;
use Walter\Cobros\Exceptions\Unreachable;
use Walter\Cobros\Facades\Cobros;
use Walter\Cobros\Models\Attempt;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Models\Payment;

/**
 * Flujo QR en tres fases (propuesta §3.7).
 *
 * 1. `startQr()` crea el `Payment` en `processing` con un ULID como
 *    `idempotency_key` y **luego** llama al banco, fuera de la transacción.
 *    Un timeout deja el pago en `unknown` (aquí `processing` con
 *    `review_reason`), para resolverlo consultando, sin generar otro QR.
 * 2. `poll()` consulta el estado real. Vencido localmente → anula y reconsulta.
 * 3. `settle()` aplica el resultado: pagado, tardío o monto distinto.
 *
 * Regla dura: el reloj local nunca rechaza un pago; como mucho dispara una
 * anulación y una reconsulta.
 */
final class ChargeFlow
{
    public function __construct(
        private readonly CredentialStore $credentials,
        private readonly GatewayThrottle $throttle,
    ) {}

    public function tenantColumn(): string
    {
        /** @var string $column */
        $column = config('cobros.tenant.column', 'site_id');

        return $column;
    }

    /**
     * Fase 1: crear el pago y pedir el QR al banco.
     */
    public function startQr(Charge $charge, ?string $driver = null, ?int $ttlSeconds = null): Payment
    {
        $driver ??= Cobros::driverNameFor($charge->getAttribute($this->tenantColumn()));

        $ttl = $ttlSeconds ?? (int) config('cobros.qr.ttl_seconds', 900);
        $expiresAt = Carbon::now()->addSeconds($ttl);

        /** @var class-string<Payment> $paymentModel */
        $paymentModel = CobrosServiceProvider::paymentModel();

        /** @var Payment $payment */
        $payment = $paymentModel::query()->create([
            'charge_id' => $charge->getKey(),
            $this->tenantColumn() => $charge->getAttribute($this->tenantColumn()),
            'status' => PaymentStatus::Processing,
            'method' => PaymentMethod::Qr,
            'driver' => $driver,
            'currency' => $charge->amount->currency,
            'amount_cents' => $charge->amount->cents,
            'idempotency_key' => (string) Str::ulid(),
            'expires_at' => $expiresAt,
        ]);

        ChargeCreated::dispatch($charge, $payment);

        $context = $this->credentials->contextFor($driver, $charge->getAttribute($this->tenantColumn()));

        /** @var CreatesQrCharges $gateway */
        $gateway = Cobros::driver($driver);

        $this->throttle->hit($driver, $charge->getAttribute($this->tenantColumn()));

        try {
            $result = $gateway->createQr(new QrRequest(
                reference: $payment->public_id,
                amount: $charge->amount,
                description: $charge->concept,
                expiresAt: $expiresAt,
                idempotencyKey: $payment->idempotency_key,
                metadata: ['charge' => $charge->public_id],
            ), $context);

            $this->storeQr($payment, $result);
        } catch (AmbiguousOutcome|Unreachable $exception) {
            // La petición pudo haberse aplicado: sin reintento automático, se
            // resolverá consultando el estado con el idempotency_key.
            $payment->forceFill(['review_reason' => $exception->getMessage()])->save();
            $this->recordAttempt($payment, $driver, 'create_qr', 'ambiguous', $exception);
        } catch (AuthFailed|Rejected|OutsideBusinessHours $exception) {
            $this->storeQrFailure($payment, $exception);
        } catch (CobrosException $exception) {
            $this->storeQrFailure($payment, $exception);
        }

        return $payment->refresh();
    }

    /**
     * Fase 2: consultar el estado y, si venció localmente, anular y reconsultar.
     */
    public function poll(Payment $payment): Payment
    {
        $driver = (string) $payment->driver;
        $context = $this->credentials->contextFor($driver, $payment->getAttribute($this->tenantColumn()));

        /** @var QueriesChargeStatus $gateway */
        $gateway = Cobros::driver($driver);

        $externalId = $payment->external_id;

        if ($externalId === null) {
            // Nunca llegó a crearse un QR: no hay nada que consultar.
            return $payment->refresh();
        }

        $this->throttle->hit($driver, $payment->getAttribute($this->tenantColumn()));

        try {
            $result = $gateway->queryChargeStatus($externalId, $context);
        } catch (CobrosException $exception) {
            $this->recordAttempt($payment, $driver, 'query', 'error', $exception);

            return $payment->refresh();
        }

        $payment->forceFill([
            'last_polled_at' => now(),
            'poll_attempts' => ((int) $payment->poll_attempts) + 1,
        ])->save();

        // Vencimiento local: solo dispara anulación + reconsulta si sigue pendiente.
        //
        // `expires_at` es un `timestamptz` y el cast `datetime` devuelve el
        // instante, así que `isPast()` compara instantes y no cadenas locales:
        // da igual la zona horaria con la que corra la sesión de PostgreSQL o
        // `app.timezone`. Nunca se compara `format('H:i')` ni texto.
        if (
            $result->status->status === ChargeStatus::Pending
            && $payment->expires_at !== null
            && $payment->expires_at->isPast()
        ) {
            $this->cancelIfPossible($payment, $context);

            try {
                $result = $gateway->queryChargeStatus($externalId, $context);
            } catch (CobrosException $exception) {
                $this->recordAttempt($payment, $driver, 'query_after_cancel', 'error', $exception);

                return $payment->refresh();
            }
        }

        $this->settle($payment, $result);

        return $payment->refresh();
    }

    /**
     * Fase 3: aplicar el resultado del banco al pago y al cobro.
     */
    public function settle(Payment $payment, ChargeStatusResult $result): void
    {
        $charge = $payment->charge;

        if (! $charge instanceof Charge) {
            return;
        }

        $status = $result->status->status;

        if ($status === ChargeStatus::Pending) {
            return;
        }

        if ($status === ChargeStatus::Paid) {
            $this->settlePaid($payment, $charge, $result);

            return;
        }

        if ($status === ChargeStatus::Expired || $status === ChargeStatus::Cancelled) {
            $payment->forceFill([
                'status' => PaymentStatus::Rejected,
                'rejected_at' => now(),
                'review_reason' => $result->status->message,
            ])->save();

            PaymentRejected::dispatch($charge, $payment, $result->status->message);

            return;
        }

        // Estado desconocido: ni pagado ni rechazado, a revisión humana.
        $payment->forceFill([
            'status' => PaymentStatus::RequiresReview,
            'review_reason' => $result->status->message ?? 'Estado no reconocido del banco.',
        ])->save();

        $charge->flagForReview($payment->review_reason ?? 'Estado no reconocido del banco.');
        PaymentNeedsReview::dispatch($charge, $payment, $payment->review_reason);
    }

    /**
     * Anula el QR en el banco si el driver puede; un rechazo no rompe el pago.
     */
    public function cancelIfPossible(Payment $payment, ?GatewayContext $context = null): void
    {
        $driver = (string) $payment->driver;
        $externalId = $payment->external_id;

        if ($externalId === null) {
            return;
        }

        $gateway = Cobros::driver($driver);

        if (! $gateway instanceof CancelsQrCharges) {
            return;
        }

        $context ??= $this->credentials->contextFor($driver, $payment->getAttribute($this->tenantColumn()));

        try {
            $gateway->cancelQr($externalId, $context);
        } catch (CobrosException $exception) {
            $this->recordAttempt($payment, $driver, 'cancel_qr', 'error', $exception);
        }
    }

    /**
     * Regenar el QR de un cobro abierto: anula el viejo y crea otro.
     *
     * Si el QR viejo resultó pagado, se aplica ese pago en vez de crear uno
     * nuevo (corrección B2 de QA).
     */
    public function regenerate(Charge $charge, Payment $oldPayment, ?int $ttlSeconds = null): Payment
    {
        $driver = (string) $oldPayment->driver;
        $context = $this->credentials->contextFor($driver, $oldPayment->getAttribute($this->tenantColumn()));

        $this->cancelIfPossible($oldPayment, $context);

        // Tras anular, se reconsulta: el banco pudo cobrarlo justo antes.
        $externalId = $oldPayment->external_id;

        if ($externalId !== null) {
            $gateway = Cobros::driver($driver);

            if ($gateway instanceof QueriesChargeStatus) {
                $result = $gateway->queryChargeStatus($externalId, $context);
                $this->settle($oldPayment->refresh(), $result);

                if ($oldPayment->refresh()->isCompleted()) {
                    return $oldPayment->refresh();
                }
            }
        }

        $oldPayment->forceFill([
            'status' => PaymentStatus::Cancelled,
            'rejected_at' => now(),
        ])->save();

        return $this->startQr($charge, $driver, $ttlSeconds);
    }

    private function settlePaid(Payment $payment, Charge $charge, ChargeStatusResult $result): void
    {
        if ($payment->isCompleted()) {
            return;
        }

        $paidAmount = $result->paidAmount ?? $payment->amount;
        $isLate = $charge->isPaid();
        $isDifferentAmount = ! $paidAmount->equals($payment->amount);

        if ($isLate || $isDifferentAmount) {
            $reason = $isLate
                ? __('cobros::messages.review.late_payment')
                : __('cobros::messages.review.different_amount');

            $payment->forceFill([
                'status' => PaymentStatus::RequiresReview,
                'received_cents' => $paidAmount->cents,
                'completed_at' => $result->paidAt ?? now(),
                'review_reason' => $reason,
            ])->save();

            $charge->flagForReview($reason);
            PaymentNeedsReview::dispatch($charge, $payment, $reason);

            if ($isLate) {
                LatePaymentReceived::dispatch($charge, $payment, $reason);
            }

            return;
        }

        $payment->forceFill([
            'status' => PaymentStatus::Completed,
            'received_cents' => $paidAmount->cents,
            'completed_at' => $result->paidAt ?? now(),
            'receipt_number' => $result->receiptNumber,
        ])->save();

        $charge->applyPaidAmount($paidAmount);
        PaymentCompleted::dispatch($charge, $payment);
        // `applyPaidAmount()` es el único punto que emite `ChargePaid` cuando el
        // cobro pasa a pagado; no se duplica aquí.
    }

    private function storeQr(Payment $payment, QrResult $result): void
    {
        $payment->forceFill([
            'external_id' => $result->externalId,
            'bank_expires_at' => $result->bankExpiresAt,
            'metadata' => array_merge((array) $payment->metadata, [
                'qr_payload' => $result->qrPayload,
                'qr_image_url' => $result->qrImageUrl,
                'deep_link' => $result->deepLink,
            ]),
        ])->save();
    }

    private function storeQrFailure(Payment $payment, CobrosException $exception): void
    {
        $payment->forceFill([
            'status' => PaymentStatus::Rejected,
            'rejected_at' => now(),
            'review_reason' => $exception->getMessage(),
        ])->save();

        $charge = $payment->charge;

        if ($charge instanceof Charge) {
            PaymentRejected::dispatch($charge, $payment, $exception->getMessage());
        }
    }

    private function recordAttempt(Payment $payment, string $driver, string $action, string $outcome, Throwable $exception): void
    {
        Attempt::query()->create([
            'payment_id' => $payment->getKey(),
            $this->tenantColumn() => $payment->getAttribute($this->tenantColumn()),
            'driver' => $driver,
            'action' => $action,
            'outcome' => $outcome,
            'error_code' => class_basename($exception),
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Walter\Cobros\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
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
use Walter\Cobros\Events\ReopenedAfterLocalReject;
use Walter\Cobros\Exceptions\AmbiguousOutcome;
use Walter\Cobros\Exceptions\AuthFailed;
use Walter\Cobros\Exceptions\CancelNotConfirmed;
use Walter\Cobros\Exceptions\CobrosException;
use Walter\Cobros\Exceptions\OutsideBusinessHours;
use Walter\Cobros\Exceptions\ReconsultNeedsReview;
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
    public function startQr(
        Charge $charge,
        ?string $driver = null,
        ?int $ttlSeconds = null,
        bool $reuseOpenQr = false,
    ): Payment {
        $driver ??= Cobros::driverNameFor($charge->getAttribute($this->tenantColumn()));

        $ttl = $ttlSeconds ?? (int) config('cobros.qr.ttl_seconds', 900);
        $expiresAt = Carbon::now()->addSeconds($ttl);

        /** @var array{payment: Payment, created: bool, charge: Charge} $started */
        $started = DB::transaction(function () use ($charge, $driver, $expiresAt, $reuseOpenQr): array {
            /** @var class-string<Charge> $chargeModel */
            $chargeModel = CobrosServiceProvider::chargeModel();

            /** @var Charge $lockedCharge */
            $lockedCharge = $chargeModel::query()
                ->withoutGlobalScopes()
                ->whereKey($charge->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($reuseOpenQr) {
                /** @var Payment|null $existing */
                $existing = $lockedCharge->payments()
                    ->where('method', PaymentMethod::Qr->value)
                    ->whereIn('status', [
                        PaymentStatus::Processing->value,
                        PaymentStatus::RequiresReview->value,
                    ])
                    ->orderByDesc('id')
                    ->first();

                if ($existing instanceof Payment) {
                    return [
                        'payment' => $existing,
                        'created' => false,
                        'charge' => $lockedCharge,
                    ];
                }
            }

            /** @var class-string<Payment> $paymentModel */
            $paymentModel = CobrosServiceProvider::paymentModel();

            /** @var Payment $payment */
            $payment = $paymentModel::query()->create([
                'charge_id' => $lockedCharge->getKey(),
                $this->tenantColumn() => $lockedCharge->getAttribute($this->tenantColumn()),
                'status' => PaymentStatus::Processing,
                'method' => PaymentMethod::Qr,
                'driver' => $driver,
                'currency' => $lockedCharge->amount->currency,
                'amount_cents' => $lockedCharge->amount->cents,
                'idempotency_key' => (string) Str::ulid(),
                'expires_at' => $expiresAt,
            ]);

            return [
                'payment' => $payment,
                'created' => true,
                'charge' => $lockedCharge,
            ];
        });

        $payment = $started['payment'];
        $lockedCharge = $started['charge'];

        if (! $started['created']) {
            return $payment->refresh();
        }

        ChargeCreated::dispatch($lockedCharge, $payment);

        $context = $this->credentials->contextFor($driver, $lockedCharge->getAttribute($this->tenantColumn()));

        /** @var CreatesQrCharges $gateway */
        $gateway = Cobros::driver($driver);

        $this->throttle->hit($driver, $lockedCharge->getAttribute($this->tenantColumn()));

        try {
            $result = $gateway->createQr(new QrRequest(
                reference: $payment->public_id,
                amount: $lockedCharge->amount,
                description: $lockedCharge->concept,
                expiresAt: $expiresAt,
                idempotencyKey: $payment->idempotency_key,
                metadata: ['charge' => $lockedCharge->public_id],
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
     * Fase 3: aplicar el resultado del banco al pago y al cobro bajo bloqueo pesimista.
     */
    public function settle(Payment $payment, ChargeStatusResult $result): void
    {
        /** @var list<object> $events */
        $events = DB::transaction(function () use ($payment, $result): array {
            $chargeId = $payment->getAttribute('charge_id');
            $detachedCharge = $payment->relationLoaded('charge') && $payment->getRelation('charge') === null;

            /** @var class-string<Charge> $chargeModel */
            $chargeModel = CobrosServiceProvider::chargeModel();

            // Orden de bloqueo consistente: Charge antes que Payment para evitar deadlocks.
            /** @var Charge|null $lockedCharge */
            $lockedCharge = ($detachedCharge || $chargeId === null)
                ? null
                : $chargeModel::query()
                    ->withoutGlobalScopes()
                    ->whereKey($chargeId)
                    ->lockForUpdate()
                    ->first();

            /** @var Payment|null $lockedPayment */
            $lockedPayment = $payment->newQuery()
                ->withoutGlobalScopes()
                ->whereKey($payment->getKey())
                ->lockForUpdate()
                ->first();

            if (! $lockedPayment instanceof Payment) {
                return [];
            }

            if (! $lockedCharge instanceof Charge) {
                // Nunca en silencio: un pago sin cobro visible es un fallo de datos
                // y queda marcado para revisión y en el log.
                $lockedPayment->forceFill([
                    'status' => PaymentStatus::RequiresReview,
                    'review_reason' => __('cobros::messages.errors.orphan_payment'),
                ])->save();

                Log::channel((string) config('cobros.log_channel') ?: config('logging.default'))
                    ->warning('cobros.orphan_payment', [
                        'payment' => $lockedPayment->public_id,
                        'charge_id' => $lockedPayment->getAttribute('charge_id'),
                    ]);

                return [];
            }

            $status = $result->status->status;

            if ($status === ChargeStatus::Pending) {
                return [];
            }

            if ($status === ChargeStatus::Paid) {
                return $this->settlePaid($lockedPayment, $lockedCharge, $result);
            }

            if ($status === ChargeStatus::Expired || $status === ChargeStatus::Cancelled) {
                if ($lockedPayment->status === PaymentStatus::Rejected || $lockedPayment->isCompleted()) {
                    return [];
                }

                $lockedPayment->forceFill([
                    'status' => PaymentStatus::Rejected,
                    'rejected_at' => now(),
                    'review_reason' => $result->status->message,
                ])->save();

                return [new PaymentRejected($lockedCharge, $lockedPayment, $result->status->message)];
            }

            // Estado desconocido: ni pagado ni rechazado, a revisión humana.
            $lockedPayment->forceFill([
                'status' => PaymentStatus::RequiresReview,
                'review_reason' => $result->status->message ?? 'Estado no reconocido del banco.',
            ])->save();

            $lockedCharge->flagForReview($lockedPayment->review_reason ?? 'Estado no reconocido del banco.');

            return [new PaymentNeedsReview($lockedCharge, $lockedPayment, $lockedPayment->review_reason)];
        });

        foreach ($events as $event) {
            Event::dispatch($event);
        }
    }

    /**
     * Anula el QR en el banco si el driver puede; un rechazo no rompe el pago.
     *
     * Tolerante a propósito: se usa en `poll()` por vencimiento del TTL, donde
     * **no** se crea otro QR después, así que un fallo de anulación solo se
     * registra. `regenerate()` usa {@see cancelStrict()} en su lugar.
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

        $this->throttle->hit($driver, $payment->getAttribute($this->tenantColumn()));

        try {
            $gateway->cancelQr($externalId, $context);
        } catch (CobrosException $exception) {
            $this->recordAttempt($payment, $driver, 'cancel_qr', 'error', $exception);
        }
    }

    /**
     * Anula el QR y **exige** confirmación del banco.
     *
     * Si el driver soporta anulación y falla, lanza {@see CancelNotConfirmed}:
     * el llamador no debe crear otro QR mientras el viejo siga vivo (doble
     * cobro). Si el driver no implementa `CancelsQrCharges`, no hay nada que
     * anular y se considera confirmado.
     *
     * @throws CancelNotConfirmed
     */
    public function cancelStrict(Payment $payment, ?GatewayContext $context = null): void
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

        $this->throttle->hit($driver, $payment->getAttribute($this->tenantColumn()));

        try {
            $gateway->cancelQr($externalId, $context);
        } catch (CobrosException $exception) {
            $this->recordAttempt($payment, $driver, 'cancel_qr', 'error', $exception);

            // Se deja constancia en el pago para que la UI y la caja sepan por
            // qué no se regeneró.
            $payment->forceFill([
                'review_reason' => __('cobros::messages.review.cancel_not_confirmed'),
            ])->save();

            throw CancelNotConfirmed::forPayment($externalId, $exception->getMessage());
        }
    }

    /**
     * Regenerar el QR de un cobro abierto: anula el viejo y crea otro.
     *
     * La anulación es **estricta**: si el banco no la confirma (500, timeout,
     * falta el `9`), se lanza {@see CancelNotConfirmed} y **no** se crea un QR
     * nuevo, porque el viejo podría seguir cobrable (doble cobro).
     *
     * Si la anulación se confirma y la reconsulta dice que el viejo se pagó, se
     * aplica ese pago en vez de crear otro (corrección B2 de QA).
     *
     * @throws CancelNotConfirmed
     */
    public function regenerate(Charge $charge, Payment $oldPayment, ?int $ttlSeconds = null): Payment
    {
        $driver = (string) $oldPayment->driver;
        $context = $this->credentials->contextFor($driver, $oldPayment->getAttribute($this->tenantColumn()));

        $externalId = $oldPayment->external_id;

        if ($externalId === null) {
            // Nunca se creó un QR en el banco: se puede generar otro sin riesgo.
            $oldPayment->forceFill([
                'status' => PaymentStatus::Cancelled,
                'rejected_at' => now(),
            ])->save();

            return $this->startQr($charge, $driver, $ttlSeconds);
        }

        // Si no se confirma la anulación, se sale antes de tocar nada.
        $this->cancelStrict($oldPayment, $context);

        // Tras anular, se reconsulta: el banco pudo cobrarlo justo antes.
        $gateway = Cobros::driver($driver);

        if ($gateway instanceof QueriesChargeStatus) {
            $this->throttle->hit($driver, $oldPayment->getAttribute($this->tenantColumn()));

            $result = $gateway->queryChargeStatus($externalId, $context);
            $this->settle($oldPayment->refresh(), $result);

            $oldPayment->refresh();

            if ($oldPayment->isCompleted()) {
                return $oldPayment;
            }

            // Estado desconocido o monto distinto: la reconsulta lo dejó en
            // revisión. No se anula localmente ni se crea otro QR.
            if ($oldPayment->needsReview()) {
                throw ReconsultNeedsReview::forPayment($externalId, $oldPayment->review_reason);
            }
        }

        $oldPayment->forceFill([
            'status' => PaymentStatus::Cancelled,
            'rejected_at' => now(),
        ])->save();

        return $this->startQr($charge, $driver, $ttlSeconds);
    }

    /**
     * @return list<object>
     */
    private function settlePaid(Payment $payment, Charge $charge, ChargeStatusResult $result): array
    {
        if ($payment->isCompleted()) {
            return [];
        }

        // B2 (decisión tomada): un pago que rechazamos localmente y el banco
        // luego reporta pagado se aplica igual, como en clinic CLN-01. Si el
        // monto difiere, la decisión de B2 también aplica: se traza la
        // reapertura y el cobro se marca para revisión por el monto.
        $wasLocallyRejected = $payment->status === PaymentStatus::Rejected;

        $paidAmount = $result->paidAmount ?? $payment->amount;
        $isLate = $charge->isPaid();
        $isDifferentAmount = ! $paidAmount->equals($payment->amount);

        if ($isLate || $isDifferentAmount) {
            $reason = $isLate
                ? __('cobros::messages.review.late_payment')
                : __('cobros::messages.review.different_amount');

            $metadata = (array) $payment->metadata;

            if ($result->receiptNumber !== null && trim($result->receiptNumber) !== '') {
                $metadata['bank_receipt_number'] = $result->receiptNumber;
            }

            if ($wasLocallyRejected) {
                $metadata['reopened_after_local_reject'] = $this->reopenTrace($payment, $result);
                $this->logReopen($payment);
            }

            $payment->forceFill([
                'status' => PaymentStatus::RequiresReview,
                'received_cents' => $paidAmount->cents,
                'completed_at' => $result->paidAt ?? now(),
                'review_reason' => $this->reviewReason($payment, $wasLocallyRejected, $reason),
                'metadata' => $metadata === [] ? null : $metadata,
            ])->save();

            $charge->flagForReview($reason);

            $events = [new PaymentNeedsReview($charge, $payment, $reason)];

            if ($wasLocallyRejected) {
                $events[] = new ReopenedAfterLocalReject($payment);
            }

            if ($isLate) {
                $events[] = new LatePaymentReceived($charge, $payment, $reason);
            }

            return $events;
        }

        $metadata = (array) $payment->metadata;

        if ($result->receiptNumber !== null && trim($result->receiptNumber) !== '') {
            $metadata['bank_receipt_number'] = $result->receiptNumber;
        }

        if ($wasLocallyRejected) {
            $metadata['reopened_after_local_reject'] = $this->reopenTrace($payment, $result);
        }

        // No se sobrescribe `receipt_number` porque el correlativo oficial lo
        // reserva la app anfitriona por sede (`ReceiptNumber`); el comprobante del
        // banco queda registrado en `metadata['bank_receipt_number']`.
        $payment->forceFill([
            'status' => PaymentStatus::Completed,
            'received_cents' => $paidAmount->cents,
            'completed_at' => $result->paidAt ?? now(),
            'metadata' => $metadata === [] ? null : $metadata,
            'review_reason' => $this->reviewReason($payment, $wasLocallyRejected, null),
        ])->save();

        $events = [];

        if ($wasLocallyRejected) {
            $this->logReopen($payment);
            $events[] = new ReopenedAfterLocalReject($payment);
        }

        $charge->applyPaidAmount($paidAmount);
        // `applyPaidAmount()` es el único punto que emite `ChargePaid` cuando el
        // cobro pasa a pagado; no se duplica aquí.
        $events[] = new PaymentCompleted($charge, $payment);

        return $events;
    }

    /**
     * Traza de reapertura que se guarda en `metadata`.
     *
     * @return array<string, mixed>
     */
    private function reopenTrace(Payment $payment, ChargeStatusResult $result): array
    {
        return [
            'at' => now()->toIso8601String(),
            'previous_reason' => $payment->review_reason,
            'bank_status' => $result->status->rawCode,
        ];
    }

    /**
     * `review_reason` final tras una reapertura.
     *
     * Si el pago no tenía motivo previo, se escribe solo la marca (sin el pipe
     * colgante `| reopened...`). Si hay un motivo nuevo (monto distinto o pago
     * tardío), se conserva y se añade la marca.
     */
    private function reviewReason(Payment $payment, bool $wasLocallyRejected, ?string $newReason): ?string
    {
        $previous = trim((string) $payment->review_reason);

        if (! $wasLocallyRejected) {
            return $newReason ?? $payment->review_reason;
        }

        $parts = array_values(array_filter(
            [$previous, $newReason, 'reopened_after_local_reject'],
            static fn (?string $part): bool => $part !== null && trim($part) !== '',
        ));

        return implode(' | ', array_unique($parts));
    }

    /**
     * Deja la reapertura en el log del módulo, sin datos sensibles.
     */
    private function logReopen(Payment $payment): void
    {
        Log::channel((string) config('cobros.log_channel') ?: config('logging.default'))
            ->info('cobros.reopened_after_local_reject', [
                'payment' => $payment->public_id,
                'external_id' => $payment->external_id,
                'driver' => $payment->driver,
            ]);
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

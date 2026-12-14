<?php

declare(strict_types=1);

namespace Walter\Cobros\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Walter\Cobros\CobrosServiceProvider;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Events\ChargePaid;
use Walter\Cobros\Events\ChargeVoided;
use Walter\Cobros\Events\PaymentCompleted;
use Walter\Cobros\Exceptions\ChargeNotPayable;
use Walter\Cobros\Models\Concerns\HasCobrosTenant;
use Walter\Cobros\Models\Concerns\HasMoneyAttributes;
use Walter\Cobros\Money;
use Walter\Cobros\Support\ChargeFlow;

/**
 * Cobro: concepto que se paga, con uno o varios intentos de pago.
 *
 * @property int $id
 * @property string $public_id
 * @property ChargeState $status
 * @property Money $amount
 * @property Money $paid_amount
 * @property string $currency
 * @property string $concept
 * @property string|null $reference
 * @property int|null $site_id
 * @property array<string, mixed>|null $metadata
 * @property string|null $reference
 * @property Carbon|null $paid_at
 */
class Charge extends Model
{
    use HasCobrosTenant;
    use HasMoneyAttributes;

    protected $table = 'cobros_charges';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ChargeState::class,
            'metadata' => 'array',
            'paid_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $charge): void {
            $charge->public_id ??= (string) Str::ulid();
        });
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        /** @var class-string<Payment> $paymentModel */
        $paymentModel = CobrosServiceProvider::paymentModel();

        // Sin scopes globales: `void()`, los totales y la verificación operan
        // sobre el cobro concreto, ya autorizado por quien llama.
        /** @var HasMany<Payment, $this> $relation */
        $relation = $this->hasMany($paymentModel, 'charge_id')->withoutGlobalScopes();

        return $relation;
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function payable(): MorphTo
    {
        return $this->morphTo();
    }

    public function isOpen(): bool
    {
        return $this->status === ChargeState::Open;
    }

    public function isPaid(): bool
    {
        return $this->status === ChargeState::Paid;
    }

    public function isVoided(): bool
    {
        return $this->status === ChargeState::Voided;
    }

    public function hasCompletedPayments(): bool
    {
        return $this->payments()->where('status', PaymentStatus::Completed->value)->exists();
    }

    public function balance(): Money
    {
        return $this->amount->subtract($this->paid_amount ?? Money::zero($this->amount->currency));
    }

    /**
     * Registra un pago en efectivo o manual sobre este cobro.
     *
     * El pago nace completado porque el cajero ya tiene el dinero y no depende
     * de un banco. Si el monto excede el saldo queda `requires_review`, nunca se
     * rechaza por el reloj ni por el monto.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordPayment(
        Money $amount,
        PaymentMethod $method = PaymentMethod::Cash,
        ?string $reference = null,
        array $metadata = [],
        ?Money $received = null,
    ): Payment {
        $this->assertPositiveAmount($amount);

        /** @var array{charge: Charge, payment: Payment, exceeds: bool} $recorded */
        $recorded = DB::transaction(function () use ($amount, $method, $reference, $metadata, $received): array {
            /** @var Charge $locked */
            $locked = $this->newQuery()
                ->withoutGlobalScopes()
                ->whereKey($this->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $locked->assertOpenForPayment();

            /** @var class-string<Payment> $paymentModel */
            $paymentModel = CobrosServiceProvider::paymentModel();

            $exceeds = $amount->greaterThan($locked->balance());

            /** @var Payment $payment */
            $payment = $paymentModel::query()->create([
                'charge_id' => $locked->getKey(),
                self::cobrosTenantColumn() => $locked->getAttribute(self::cobrosTenantColumn()),
                'status' => $exceeds ? PaymentStatus::RequiresReview : PaymentStatus::Completed,
                'method' => $method,
                'currency' => $amount->currency,
                'amount_cents' => $amount->cents,
                'received_cents' => $received?->cents,
                'change_cents' => $received !== null && $received->greaterThan($amount) ? $received->subtract($amount)->cents : null,
                'reference' => $reference,
                'metadata' => $metadata === [] ? null : $metadata,
                'completed_at' => $exceeds ? null : now(),
                'review_reason' => $exceeds ? __('cobros::messages.review.overpayment') : null,
            ]);

            if (! $exceeds) {
                $locked->applyPaidAmount($amount);
            }

            return [
                'charge' => $locked->refresh(),
                'payment' => $payment,
                'exceeds' => $exceeds,
            ];
        });

        $this->setRawAttributes($recorded['charge']->getAttributes(), true);

        if (! $recorded['exceeds']) {
            PaymentCompleted::dispatch($recorded['charge'], $recorded['payment']);
        }

        return $recorded['payment'];
    }

    /**
     * Inicia un pago con QR (fase 1 de {@see ChargeFlow}).
     */
    public function payWithQr(?string $driver = null, ?int $ttlSeconds = null): Payment
    {
        return app(ChargeFlow::class)->startQr($this, $driver, $ttlSeconds);
    }

    /**
     * Anula el cobro. Se bloquea si ya tiene pagos completados.
     */
    public function void(string $reason): void
    {
        /** @var array{charge: Charge, voided: bool} $outcome */
        $outcome = DB::transaction(function () use ($reason): array {
            /** @var Charge $locked */
            $locked = $this->newQuery()
                ->withoutGlobalScopes()
                ->whereKey($this->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->hasCompletedPayments()) {
                throw ChargeNotPayable::because(__('cobros::messages.errors.cannot_void_paid'));
            }

            if ($locked->isVoided()) {
                return ['charge' => $locked, 'voided' => false];
            }

            $locked->forceFill([
                'status' => ChargeState::Voided,
                'voided_at' => now(),
                'void_reason' => $reason,
            ])->save();

            return ['charge' => $locked->refresh(), 'voided' => true];
        });

        $this->setRawAttributes($outcome['charge']->getAttributes(), true);

        if ($outcome['voided']) {
            ChargeVoided::dispatch($outcome['charge'], null, $reason);
        }
    }

    /**
     * Suma el importe pagado y cierra el cobro cuando cubre el total.
     */
    public function applyPaidAmount(Money $amount): void
    {
        $paid = ($this->paid_amount ?? Money::zero($this->amount->currency))->add($amount);
        $isFullyPaid = $paid->greaterThan($this->amount) || $paid->equals($this->amount);

        // `paid_amount` es un accessor de solo lectura: hay que escribir en la
        // columna `*_cents`. Se usa `forceFill` (no `setRawAttributes`, que
        // reemplaza los originales y hacía que el `save()` no detectara cambios,
        // de modo que un pago parcial no se persistía).
        //
        // `paid_at` solo se marca cuando el cobro queda saldado; en un pago
        // parcial el cobro sigue abierto y la fecha de pago no existe todavía.
        $this->forceFill([
            'paid_amount_cents' => $paid->cents,
            'status' => $isFullyPaid ? ChargeState::Paid : $this->status,
            'paid_at' => $isFullyPaid ? ($this->paid_at ?? now()) : null,
        ])->save();

        if ($this->status === ChargeState::Paid) {
            ChargePaid::dispatch($this);
        }
    }

    /**
     * Marca el cobro en revisión sin rechazar el pago.
     */
    public function flagForReview(string $reason): void
    {
        $this->forceFill([
            'status' => ChargeState::RequiresReview,
            'metadata' => array_merge((array) $this->metadata, ['review_reason' => $reason]),
        ])->save();
    }

    private function assertOpenForPayment(): void
    {
        if ($this->isVoided()) {
            throw ChargeNotPayable::because(__('cobros::messages.errors.charge_voided'));
        }
    }

    /**
     * Un pago de cero o negativo no es dinero: se rechaza en el modelo para que
     * ninguna vía (acción, API, comando) lo cuele.
     */
    private function assertPositiveAmount(Money $amount): void
    {
        if ($amount->cents <= 0) {
            throw ChargeNotPayable::because(__('cobros::messages.errors.amount_must_be_positive'));
        }
    }
}

<?php

declare(strict_types=1);

namespace Walter\Cobros\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Models\Concerns\HasCobrosTenant;
use Walter\Cobros\Models\Concerns\HasMoneyAttributes;
use Walter\Cobros\Money;

/**
 * Pago: intento concreto de cobrar un {@see Charge}.
 *
 * @property int $id
 * @property string $public_id
 * @property PaymentStatus $status
 * @property PaymentMethod $method
 * @property Money $amount
 * @property string $idempotency_key
 * @property string|null $external_id
 * @property string|null $driver
 * @property string|null $receipt_number
 * @property int $poll_attempts
 * @property Carbon|null $last_polled_at
 * @property Carbon|null $created_at
 * @property Carbon|null $expires_at
 * @property array<string, mixed>|null $metadata
 * @property string|null $review_reason
 */
class Payment extends Model
{
    use HasCobrosTenant;
    use HasMoneyAttributes;

    protected $table = 'cobros_payments';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => PaymentStatus::class,
            'method' => PaymentMethod::class,
            'metadata' => 'array',
            'completed_at' => 'datetime',
            'rejected_at' => 'datetime',
            'expires_at' => 'datetime',
            'bank_expires_at' => 'datetime',
            'last_polled_at' => 'datetime',
            'poll_attempts' => 'integer',
        ];
    }

    /**
     * Monto recibido en efectivo, si aplica.
     */
    public function receivedAmount(): ?Money
    {
        $cents = $this->getAttribute('received_cents');

        return $cents === null ? null : new Money((int) $cents, (string) $this->getAttribute('currency'));
    }

    /**
     * Vuelto entregado, si aplica.
     */
    public function changeAmount(): ?Money
    {
        $cents = $this->getAttribute('change_cents');

        return $cents === null ? null : new Money((int) $cents, (string) $this->getAttribute('currency'));
    }

    protected static function booted(): void
    {
        static::creating(function (self $payment): void {
            $payment->public_id ??= (string) Str::ulid();
            $payment->idempotency_key ??= (string) Str::ulid();
        });
    }

    /**
     * @return BelongsTo<Charge, $this>
     */
    public function charge(): BelongsTo
    {
        /** @var BelongsTo<Charge, $this> $relation */
        $relation = $this->belongsTo(Charge::class, 'charge_id');

        return $relation;
    }

    public function isProcessing(): bool
    {
        return $this->status === PaymentStatus::Processing;
    }

    public function isCompleted(): bool
    {
        return $this->status === PaymentStatus::Completed;
    }

    public function needsReview(): bool
    {
        return $this->status === PaymentStatus::RequiresReview;
    }

    /**
     * ¿El estado del pago permite volver a consultarlo?
     */
    public function isPollable(): bool
    {
        return $this->isProcessing();
    }
}

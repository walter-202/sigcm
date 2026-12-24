<?php

declare(strict_types=1);

namespace Walter\Waitlist\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Walter\Waitlist\Enums\WaitlistStatus;

/**
 * Entrada en la lista de espera FIFO para una franja específica.
 *
 * @property int $id
 * @property string $resource_key
 * @property Carbon $slot_starts_at
 * @property Carbon $slot_ends_at
 * @property string $subscriber_type
 * @property int $subscriber_id
 * @property WaitlistStatus $status
 * @property int $priority
 * @property Carbon|null $offered_at
 * @property Carbon|null $offer_expires_at
 * @property Carbon|null $booked_at
 * @property string|null $booked_reference
 * @property Carbon|null $cancelled_at
 * @property int|null $created_by
 * @property array<string, mixed>|null $metadata
 */
class WaitlistEntry extends Model
{
    protected $table = 'waitlist_entries';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'slot_starts_at' => 'datetime',
            'slot_ends_at' => 'datetime',
            'status' => WaitlistStatus::class,
            'priority' => 'integer',
            'offered_at' => 'datetime',
            'offer_expires_at' => 'datetime',
            'booked_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public static function tenantColumn(): string
    {
        return (string) config('waitlist.tenant.column', 'site_id');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', WaitlistStatus::activeValues());
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForSlot(
        Builder $query,
        ?int $tenantId,
        string $resourceKey,
        CarbonInterface $startsAt,
    ): Builder {
        $column = self::tenantColumn();

        if ($tenantId === null) {
            $query->whereNull($column);
        } else {
            $query->where($column, $tenantId);
        }

        return $query
            ->where('resource_key', $resourceKey)
            ->where('slot_starts_at', $startsAt->toDateTimeString());
    }

    public function offerIsExpired(?CarbonInterface $now = null): bool
    {
        if ($this->status !== WaitlistStatus::Offered || $this->offer_expires_at === null) {
            return false;
        }

        return $this->offer_expires_at->lte($now ?? now());
    }

    public function canLeave(): bool
    {
        return $this->status->canLeave();
    }

    public function tenantId(): ?int
    {
        $value = $this->getAttribute(self::tenantColumn());

        return $value === null ? null : (int) $value;
    }
}

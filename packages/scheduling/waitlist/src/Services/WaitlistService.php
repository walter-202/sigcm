<?php

declare(strict_types=1);

namespace Walter\Waitlist\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Walter\Waitlist\Contracts\SlotAvailabilityChecker;
use Walter\Waitlist\Contracts\SlotCandidateFilter;
use Walter\Waitlist\Data\WaitlistJoinRequest;
use Walter\Waitlist\Enums\WaitlistStatus;
use Walter\Waitlist\Events\WaitlistEntryBooked;
use Walter\Waitlist\Events\WaitlistOfferExpired;
use Walter\Waitlist\Events\WaitlistSlotOffered;
use Walter\Waitlist\Exceptions\WaitlistException;
use Walter\Waitlist\Models\WaitlistEntry;

/**
 * Orquesta cola de espera FIFO con prioridades, ofertas con vencimiento y reconciliación atómica.
 */
final class WaitlistService
{
    public function __construct(
        private readonly SlotAvailabilityChecker $availability,
    ) {}

    public function join(WaitlistJoinRequest $request): WaitlistEntry
    {
        if ($request->endsAt->lte($request->startsAt)) {
            throw new WaitlistException((string) __('waitlist::messages.errors.invalid_range'));
        }

        if ($request->startsAt->lt(now())) {
            throw new WaitlistException((string) __('waitlist::messages.errors.past_slot'));
        }

        if (
            $request->rejectIfAvailable
            && $this->availability->isAvailable($request->tenantId, $request->resourceKey, $request->startsAt, $request->endsAt)
        ) {
            throw new WaitlistException((string) __('waitlist::messages.errors.slot_currently_available'));
        }

        return DB::transaction(function () use ($request): WaitlistEntry {
            $exists = WaitlistEntry::query()
                ->forSlot($request->tenantId, $request->resourceKey, $request->startsAt)
                ->where('subscriber_type', $request->subscriberType)
                ->where('subscriber_id', $request->subscriberId)
                ->active()
                ->lockForUpdate()
                ->exists();

            if ($exists) {
                throw new WaitlistException((string) __('waitlist::messages.errors.already_waiting'));
            }

            /** @var WaitlistEntry $entry */
            $entry = WaitlistEntry::query()->create([
                WaitlistEntry::tenantColumn() => $request->tenantId,
                'resource_key' => $request->resourceKey,
                'slot_starts_at' => $request->startsAt,
                'slot_ends_at' => $request->endsAt,
                'subscriber_type' => $request->subscriberType,
                'subscriber_id' => $request->subscriberId,
                'status' => WaitlistStatus::Waiting,
                'priority' => $request->priority,
                'created_by' => $request->createdBy,
                'metadata' => $request->metadata === [] ? null : $request->metadata,
            ]);

            return $entry;
        });
    }

    public function leave(WaitlistEntry $entry): WaitlistEntry
    {
        [$cancelled, $wasOffered] = DB::transaction(function () use ($entry): array {
            // El estado mostrado en la tabla pudo cambiar antes de confirmar.
            $current = WaitlistEntry::query()->lockForUpdate()->findOrFail($entry->getKey());
            if (! $current->canLeave()) {
                throw new WaitlistException((string) __('waitlist::messages.errors.cannot_leave'));
            }

            $wasOffered = $current->status === WaitlistStatus::Offered;
            $current->forceFill([
                'status' => WaitlistStatus::Cancelled,
                'offer_expires_at' => null,
                'cancelled_at' => now(),
            ])->save();

            return [$current, $wasOffered];
        });

        if ($wasOffered) {
            $this->reconcileSlot(
                $cancelled->tenantId(),
                $cancelled->resource_key,
                $cancelled->slot_starts_at,
                $cancelled->slot_ends_at,
            );
        }

        return $cancelled;
    }

    /**
     * Expira ofertas vencidas para la franja y ofrece el cupo al siguiente en cola FIFO si sigue libre.
     */
    public function reconcileSlot(
        ?int $tenantId,
        string $resourceKey,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
    ): ?WaitlistEntry {
        $expiredEntries = [];

        /** @var WaitlistEntry|null $offered */
        $offered = DB::transaction(function () use ($tenantId, $resourceKey, $startsAt, &$expiredEntries): ?WaitlistEntry {
            $now = CarbonImmutable::now();

            $entries = WaitlistEntry::query()
                ->forSlot($tenantId, $resourceKey, $startsAt)
                ->active()
                ->orderByDesc('priority')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($entries as $entry) {
                if ($entry->offerIsExpired($now)) {
                    $entry->forceFill([
                        'status' => WaitlistStatus::Expired,
                        'offer_expires_at' => null,
                    ])->save();
                    $expiredEntries[] = $entry->fresh() ?? $entry;
                }
            }

            if ($startsAt->lte($now)) {
                return null;
            }

            // El inicio identifica la cola. La duración válida es la del siguiente
            // suscriptor, aunque otra cita más corta haya disparado el proceso.
            if ($entries->contains(fn (WaitlistEntry $entry): bool => $entry->status === WaitlistStatus::Offered)) {
                return null;
            }

            $next = $entries->first(fn (WaitlistEntry $entry): bool => $entry->status === WaitlistStatus::Waiting);
            if ($next === null || ! $this->availability->isAvailable($tenantId, $resourceKey, $startsAt, $next->slot_ends_at)) {
                return null;
            }

            $ttlMinutes = max(1, (int) config('waitlist.offer_ttl_minutes', 15));

            $next->forceFill([
                'status' => WaitlistStatus::Offered,
                'offered_at' => $now,
                'offer_expires_at' => $now->addMinutes($ttlMinutes)->min($startsAt),
            ])->save();

            return $next->fresh() ?? $next;
        });

        foreach ($expiredEntries as $expired) {
            WaitlistOfferExpired::dispatch($expired);
        }

        if ($offered instanceof WaitlistEntry) {
            WaitlistSlotOffered::dispatch($offered);
        }

        return $offered;
    }

    /**
     * Marca la entrada del suscriptor como reservada y cierra ofertas competidoras si el cupo se llenó.
     */
    public function markBooked(
        ?int $tenantId,
        string $resourceKey,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
        string $subscriberType,
        int $subscriberId,
        ?string $bookedReference = null,
    ): ?WaitlistEntry {
        /** @var WaitlistEntry|null $booked */
        $booked = DB::transaction(function () use (
            $tenantId,
            $resourceKey,
            $startsAt,
            $endsAt,
            $subscriberType,
            $subscriberId,
            $bookedReference,
        ): ?WaitlistEntry {
            /** @var WaitlistEntry|null $entry */
            $entry = WaitlistEntry::query()
                ->forSlot($tenantId, $resourceKey, $startsAt)
                ->where('subscriber_type', $subscriberType)
                ->where('subscriber_id', $subscriberId)
                ->active()
                ->lockForUpdate()
                ->first();

            if ($entry instanceof WaitlistEntry) {
                $entry->forceFill([
                    'status' => WaitlistStatus::Booked,
                    'booked_at' => now(),
                    'booked_reference' => $bookedReference,
                    'offer_expires_at' => null,
                ])->save();
            }

            if (! $this->availability->isAvailable($tenantId, $resourceKey, $startsAt, $endsAt)) {
                WaitlistEntry::query()
                    ->forSlot($tenantId, $resourceKey, $startsAt)
                    ->where('status', WaitlistStatus::Offered->value)
                    ->when($entry instanceof WaitlistEntry, static fn ($q) => $q->whereKeyNot($entry->getKey()))
                    ->update([
                        'status' => WaitlistStatus::Expired->value,
                        'offer_expires_at' => null,
                    ]);
            }

            return $entry?->fresh();
        });

        if ($booked instanceof WaitlistEntry) {
            WaitlistEntryBooked::dispatch($booked);
        }

        return $booked;
    }

    /**
     * Expira entradas vencidas y reconcilia franjas activas.
     *
     * @return array{expired_past: int, offered: int}
     */
    public function processDue(?int $tenantId = null): array
    {
        $now = CarbonImmutable::now();

        $tenantColumn = WaitlistEntry::tenantColumn();
        $active = WaitlistEntry::query()->active();
        if ($tenantId !== null) {
            $active->where($tenantColumn, $tenantId);
        }

        $expiredPast = (clone $active)
            ->where('slot_starts_at', '<=', $now)
            ->update([
                'status' => WaitlistStatus::Expired->value,
                'offer_expires_at' => null,
            ]);

        $active->where('slot_starts_at', '>', $now);
        $filter = $this->availability;
        if ($filter instanceof SlotCandidateFilter) {
            $active->where(function (Builder $query) use ($now, $filter): void {
                // La caducidad de una oferta se procesa incluso con la franja ocupada.
                $query->where(function (Builder $due) use ($now): void {
                    $due->where('status', WaitlistStatus::Offered->value)
                        ->where('offer_expires_at', '<=', $now);
                })->orWhere(function (Builder $waiting) use ($filter): void {
                    $waiting->where('status', WaitlistStatus::Waiting->value);
                    $filter->excludeOccupiedSlots($waiting);
                });
            });
        }

        // Una fila por cola. La prioridad y la duración se releen bajo bloqueo.
        $representatives = $active->selectRaw('MIN(id)')
            ->groupBy($tenantColumn, 'resource_key', 'slot_starts_at');
        $groups = WaitlistEntry::query()->whereIn('id', $representatives)
            ->select([$tenantColumn, 'resource_key', 'slot_starts_at', 'slot_ends_at'])
            ->orderBy('id')->cursor();

        $offeredCount = 0;
        foreach ($groups as $group) {
            $tenantId = $group->tenantId();
            $offered = $this->reconcileSlot(
                tenantId: $tenantId,
                resourceKey: (string) $group->resource_key,
                startsAt: $group->slot_starts_at->toImmutable(),
                endsAt: $group->slot_ends_at->toImmutable(),
            );

            if ($offered instanceof WaitlistEntry) {
                $offeredCount++;
            }
        }

        return [
            'expired_past' => $expiredPast,
            'offered' => $offeredCount,
        ];
    }
}

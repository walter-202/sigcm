<?php

declare(strict_types=1);

namespace Walter\Waitlist\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Walter\Waitlist\Contracts\SlotAvailabilityChecker;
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
        $offered = DB::transaction(function () use ($tenantId, $resourceKey, $startsAt, $endsAt, &$expiredEntries): ?WaitlistEntry {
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

            if (! $this->availability->isAvailable($tenantId, $resourceKey, $startsAt, $endsAt)) {
                return null;
            }

            $activeOfferExists = WaitlistEntry::query()
                ->forSlot($tenantId, $resourceKey, $startsAt)
                ->where('status', WaitlistStatus::Offered->value)
                ->lockForUpdate()
                ->exists();

            if ($activeOfferExists) {
                return null;
            }

            /** @var WaitlistEntry|null $next */
            $next = WaitlistEntry::query()
                ->forSlot($tenantId, $resourceKey, $startsAt)
                ->where('status', WaitlistStatus::Waiting->value)
                ->orderByDesc('priority')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if (! $next instanceof WaitlistEntry) {
                return null;
            }

            $ttlMinutes = max(1, (int) config('waitlist.offer_ttl_minutes', 15));

            $next->forceFill([
                'status' => WaitlistStatus::Offered,
                'offered_at' => $now,
                'offer_expires_at' => $now->addMinutes($ttlMinutes),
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
    public function processDue(): array
    {
        $now = CarbonImmutable::now();

        $expiredPast = WaitlistEntry::query()
            ->active()
            ->where('slot_starts_at', '<=', $now)
            ->update([
                'status' => WaitlistStatus::Expired->value,
                'offer_expires_at' => null,
            ]);

        $tenantColumn = WaitlistEntry::tenantColumn();
        $groups = WaitlistEntry::query()
            ->active()
            ->where('slot_starts_at', '>', $now)
            ->orderBy('id')
            ->get([$tenantColumn, 'resource_key', 'slot_starts_at', 'slot_ends_at']);

        $seen = [];
        $offeredCount = 0;

        foreach ($groups as $group) {
            $tenantId = $group->tenantId();
            $key = implode('|', [
                (string) ($tenantId ?? 'null'),
                (string) $group->resource_key,
                $group->slot_starts_at->toIso8601String(),
            ]);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;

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

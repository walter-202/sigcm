<?php

declare(strict_types=1);

namespace Walter\Inventory\Services;

use Illuminate\Support\Facades\DB;
use Walter\Inventory\Data\DispenseLine;
use Walter\Inventory\Enums\MovementType;
use Walter\Inventory\Events\LowStockDetected;
use Walter\Inventory\Events\StockDispensed;
use Walter\Inventory\Exceptions\InventoryException;
use Walter\Inventory\Models\InventoryItem;
use Walter\Inventory\Models\InventoryMovement;

/**
 * Operaciones atómicas de inventario con bloqueo de fila (`lockForUpdate`) y kardex append-only.
 *
 * Impide dispensar ítems inactivos, vencidos (tanto medicamentos como materiales/consumibles)
 * o con stock insuficiente.
 */
final class InventoryService
{
    /** @param array<string, mixed> $attributes */
    public function createItem(array $attributes, ?int $tenantId, int $initialQuantity = 0, ?int $performedBy = null): InventoryItem
    {
        if ($initialQuantity < 0) {
            throw new InventoryException((string) __('inventory::messages.errors.quantity_must_be_positive'));
        }

        return DB::transaction(function () use ($attributes, $tenantId, $initialQuantity, $performedBy): InventoryItem {
            $attributes[InventoryItem::tenantColumn()] = $tenantId;
            $attributes['stock_quantity'] = 0;
            $item = InventoryItem::query()->create($attributes);

            if ($initialQuantity > 0) {
                $this->receiveStock($item, $initialQuantity, $performedBy);
            }

            return $item->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function receiveStock(
        InventoryItem|int $item,
        int $quantity,
        ?int $performedBy = null,
        ?string $batchNumber = null,
        ?string $reason = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
        array $metadata = [],
    ): InventoryMovement {
        if ($quantity <= 0) {
            throw new InventoryException((string) __('inventory::messages.errors.quantity_must_be_positive'));
        }

        return DB::transaction(function () use (
            $item,
            $quantity,
            $performedBy,
            $batchNumber,
            $reason,
            $referenceType,
            $referenceId,
            $metadata,
        ): InventoryMovement {
            $locked = $this->lockItem($item);
            $before = (int) $locked->stock_quantity;
            $after = $before + $quantity;

            $locked->forceFill([
                'stock_quantity' => $after,
                'batch_number' => $batchNumber ?? $locked->batch_number,
            ])->save();

            return $this->recordMovement(
                item: $locked,
                type: MovementType::StockIn,
                delta: $quantity,
                before: $before,
                after: $after,
                batchNumber: $batchNumber ?? $locked->batch_number,
                performedBy: $performedBy,
                reason: $reason,
                referenceType: $referenceType,
                referenceId: $referenceId,
                metadata: $metadata,
            );
        });
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function dispense(
        InventoryItem|int $item,
        int $quantity,
        ?int $performedBy = null,
        ?string $batchNumber = null,
        ?string $reason = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
        array $metadata = [],
    ): InventoryMovement {
        if ($quantity <= 0) {
            throw new InventoryException((string) __('inventory::messages.errors.quantity_must_be_positive'));
        }

        /** @var array{item: InventoryItem, movement: InventoryMovement, lowStock: bool} $result */
        $result = DB::transaction(function () use (
            $item,
            $quantity,
            $performedBy,
            $batchNumber,
            $reason,
            $referenceType,
            $referenceId,
            $metadata,
        ): array {
            $locked = $this->lockItem($item);
            $this->assertDispensable($locked, $quantity);

            $before = (int) $locked->stock_quantity;
            $after = $before - $quantity;

            $locked->forceFill(['stock_quantity' => $after])->save();

            $movement = $this->recordMovement(
                item: $locked,
                type: MovementType::DispenseOut,
                delta: -$quantity,
                before: $before,
                after: $after,
                batchNumber: $batchNumber ?? $locked->batch_number,
                performedBy: $performedBy,
                reason: $reason,
                referenceType: $referenceType,
                referenceId: $referenceId,
                metadata: $metadata,
            );

            $freshItem = $locked->fresh() ?? $locked;

            return [
                'item' => $freshItem,
                'movement' => $movement,
                'lowStock' => $freshItem->isLowStock(),
            ];
        });

        StockDispensed::dispatch($result['item'], $result['movement']);

        if ($result['lowStock']) {
            LowStockDetected::dispatch($result['item']);
        }

        return $result['movement'];
    }

    /**
     * Dispensa múltiples ítems en una sola transacción atómica (todo o nada).
     *
     * @param  list<DispenseLine>  $lines
     * @return list<InventoryMovement>
     */
    public function dispenseBatch(
        array $lines,
        ?int $performedBy = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
    ): array {
        /** @var list<array{item: InventoryItem, movement: InventoryMovement, lowStock: bool}> $dispatched */
        $dispatched = DB::transaction(function () use ($lines, $performedBy, $referenceType, $referenceId): array {
            $results = [];

            foreach ($lines as $line) {
                if ($line->quantity <= 0) {
                    throw new InventoryException((string) __('inventory::messages.errors.quantity_must_be_positive'));
                }

                $locked = $this->lockItem($line->itemId);
                $this->assertDispensable($locked, $line->quantity);

                $before = (int) $locked->stock_quantity;
                $after = $before - $line->quantity;
                $locked->forceFill(['stock_quantity' => $after])->save();

                $movement = $this->recordMovement(
                    item: $locked,
                    type: MovementType::DispenseOut,
                    delta: -$line->quantity,
                    before: $before,
                    after: $after,
                    batchNumber: $line->batchNumber ?? $locked->batch_number,
                    performedBy: $performedBy,
                    reason: $line->reason,
                    referenceType: $referenceType,
                    referenceId: $referenceId,
                    metadata: [],
                );

                $fresh = $locked->fresh() ?? $locked;
                $results[] = [
                    'item' => $fresh,
                    'movement' => $movement,
                    'lowStock' => $fresh->isLowStock(),
                ];
            }

            return $results;
        });

        $movements = [];

        foreach ($dispatched as $entry) {
            StockDispensed::dispatch($entry['item'], $entry['movement']);
            if ($entry['lowStock']) {
                LowStockDetected::dispatch($entry['item']);
            }
            $movements[] = $entry['movement'];
        }

        return $movements;
    }

    public function adjust(
        InventoryItem|int $item,
        int $delta,
        string $reason,
        ?int $performedBy = null,
    ): InventoryMovement {
        return DB::transaction(function () use ($item, $delta, $reason, $performedBy): InventoryMovement {
            $locked = $this->lockItem($item);
            $before = (int) $locked->stock_quantity;
            $after = $before + $delta;

            if ($after < 0) {
                throw new InventoryException((string) __('inventory::messages.errors.negative_balance', [
                    'item' => $locked->name,
                ]));
            }

            $locked->forceFill(['stock_quantity' => $after])->save();

            return $this->recordMovement(
                item: $locked,
                type: MovementType::Adjustment,
                delta: $delta,
                before: $before,
                after: $after,
                batchNumber: $locked->batch_number,
                performedBy: $performedBy,
                reason: $reason,
                referenceType: null,
                referenceId: null,
                metadata: [],
            );
        });
    }

    public function recordWaste(
        InventoryItem|int $item,
        int $quantity,
        string $reason,
        ?int $performedBy = null,
    ): InventoryMovement {
        if ($quantity <= 0) {
            throw new InventoryException((string) __('inventory::messages.errors.quantity_must_be_positive'));
        }

        return DB::transaction(function () use ($item, $quantity, $reason, $performedBy): InventoryMovement {
            $locked = $this->lockItem($item);
            $before = (int) $locked->stock_quantity;

            if ($before < $quantity) {
                throw new InventoryException((string) __('inventory::messages.errors.insufficient_stock', [
                    'item' => $locked->name,
                    'available' => $before,
                    'requested' => $quantity,
                ]));
            }

            $after = $before - $quantity;
            $locked->forceFill(['stock_quantity' => $after])->save();

            return $this->recordMovement(
                item: $locked,
                type: MovementType::WasteOut,
                delta: -$quantity,
                before: $before,
                after: $after,
                batchNumber: $locked->batch_number,
                performedBy: $performedBy,
                reason: $reason,
                referenceType: null,
                referenceId: null,
                metadata: [],
            );
        });
    }

    private function lockItem(InventoryItem|int $item): InventoryItem
    {
        $id = $item instanceof InventoryItem ? (int) $item->getKey() : $item;

        /** @var InventoryItem $locked */
        $locked = InventoryItem::query()
            ->whereKey($id)
            ->lockForUpdate()
            ->firstOrFail();

        return $locked;
    }

    private function assertDispensable(InventoryItem $item, int $requested): void
    {
        if (! $item->is_active) {
            throw new InventoryException((string) __('inventory::messages.errors.inactive_item', [
                'item' => $item->name,
            ]));
        }

        if ($item->isExpired()) {
            throw new InventoryException((string) __('inventory::messages.errors.expired_item', [
                'item' => $item->name,
                'date' => $item->expires_at?->format('d/m/Y') ?? '',
            ]));
        }

        if ($item->stock_quantity < $requested) {
            throw new InventoryException((string) __('inventory::messages.errors.insufficient_stock', [
                'item' => $item->name,
                'available' => $item->stock_quantity,
                'requested' => $requested,
            ]));
        }
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function recordMovement(
        InventoryItem $item,
        MovementType $type,
        int $delta,
        int $before,
        int $after,
        ?string $batchNumber,
        ?int $performedBy,
        ?string $reason,
        ?string $referenceType,
        ?int $referenceId,
        array $metadata,
    ): InventoryMovement {
        /** @var InventoryMovement $movement */
        $movement = InventoryMovement::query()->create([
            InventoryItem::tenantColumn() => $item->tenantId(),
            'inventory_item_id' => $item->getKey(),
            'movement_type' => $type,
            'quantity_delta' => $delta,
            'balance_before' => $before,
            'balance_after' => $after,
            'batch_number' => $batchNumber,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'performed_by' => $performedBy,
            'reason' => $reason,
            'metadata' => $metadata === [] ? null : $metadata,
            'created_at' => now(),
        ]);

        return $movement;
    }
}

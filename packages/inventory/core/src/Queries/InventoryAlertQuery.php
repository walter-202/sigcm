<?php

declare(strict_types=1);

namespace Walter\Inventory\Queries;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Walter\Inventory\Data\InventoryAlertSummary;
use Walter\Inventory\Models\InventoryItem;

/**
 * Consultas de alertas de stock bajo, agotados, vencidos y próximos a vencer por sede/tenant.
 */
final class InventoryAlertQuery
{
    public function summary(?int $tenantId = null, ?int $warningDays = null): InventoryAlertSummary
    {
        $days = $warningDays ?? (int) config('inventory.expiry_warning_days', 30);

        return new InventoryAlertSummary(
            lowStockCount: $this->lowStock($tenantId)->count(),
            outOfStockCount: $this->outOfStock($tenantId)->count(),
            expiredCount: $this->expired($tenantId)->count(),
            expiringSoonCount: $this->expiringSoon($tenantId, $days)->count(),
        );
    }

    /**
     * @return Builder<InventoryItem>
     */
    public function lowStock(?int $tenantId = null): Builder
    {
        return $this->baseQuery($tenantId)
            ->whereColumn('stock_quantity', '<=', 'min_quantity');
    }

    /**
     * @return Builder<InventoryItem>
     */
    public function outOfStock(?int $tenantId = null): Builder
    {
        return $this->baseQuery($tenantId)
            ->where('stock_quantity', '<=', 0);
    }

    /**
     * @return Builder<InventoryItem>
     */
    public function expired(?int $tenantId = null): Builder
    {
        return $this->baseQuery($tenantId)
            ->whereNotNull('expires_at')
            ->whereDate('expires_at', '<', Carbon::today()->toDateString());
    }

    /**
     * @return Builder<InventoryItem>
     */
    public function expiringSoon(?int $tenantId = null, ?int $warningDays = null): Builder
    {
        $days = max(1, $warningDays ?? (int) config('inventory.expiry_warning_days', 30));
        $today = Carbon::today();

        return $this->baseQuery($tenantId)
            ->whereNotNull('expires_at')
            ->whereDate('expires_at', '>=', $today->toDateString())
            ->whereDate('expires_at', '<=', $today->copy()->addDays($days)->toDateString());
    }

    /**
     * @return Builder<InventoryItem>
     */
    private function baseQuery(?int $tenantId): Builder
    {
        $query = InventoryItem::query()->where('is_active', true);

        if ($tenantId !== null) {
            $query->where(InventoryItem::tenantColumn(), $tenantId);
        }

        return $query;
    }
}

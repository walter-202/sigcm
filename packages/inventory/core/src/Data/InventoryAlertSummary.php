<?php

declare(strict_types=1);

namespace Walter\Inventory\Data;

/**
 * Resumen de alertas operativas de inventario para una sede o global.
 */
final readonly class InventoryAlertSummary
{
    public function __construct(
        public int $lowStockCount,
        public int $outOfStockCount,
        public int $expiredCount,
        public int $expiringSoonCount,
    ) {}

    public function totalAlerts(): int
    {
        return $this->lowStockCount + $this->expiredCount + $this->expiringSoonCount;
    }
}

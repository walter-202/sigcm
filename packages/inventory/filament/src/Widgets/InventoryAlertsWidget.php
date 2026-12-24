<?php

declare(strict_types=1);

namespace Walter\Inventory\Filament\Widgets;

use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Walter\Inventory\Filament\InventoryFilamentPlugin;
use Walter\Inventory\Queries\InventoryAlertQuery;

class InventoryAlertsWidget extends StatsOverviewWidget
{
    /**
     * @return array<int, Stat>
     */
    protected function getStats(): array
    {
        $tenantId = self::resolveTenantId();
        $summary = app(InventoryAlertQuery::class)->summary($tenantId);

        return [
            Stat::make(__('inventory-filament::messages.widget.low_stock'), $summary->lowStockCount)
                ->color($summary->lowStockCount > 0 ? 'warning' : 'success'),
            Stat::make(__('inventory-filament::messages.widget.out_of_stock'), $summary->outOfStockCount)
                ->color($summary->outOfStockCount > 0 ? 'danger' : 'success'),
            Stat::make(__('inventory-filament::messages.widget.expired'), $summary->expiredCount)
                ->color($summary->expiredCount > 0 ? 'danger' : 'success'),
            Stat::make(__('inventory-filament::messages.widget.expiring_soon'), $summary->expiringSoonCount)
                ->color($summary->expiringSoonCount > 0 ? 'warning' : 'info'),
        ];
    }

    private static function resolveTenantId(): ?int
    {
        $panel = Filament::getCurrentPanel();

        if ($panel === null || ! $panel->hasPlugin('filament-inventory')) {
            return null;
        }

        $plugin = $panel->getPlugin('filament-inventory');

        return $plugin instanceof InventoryFilamentPlugin ? $plugin->resolveCurrentSiteId() : null;
    }
}

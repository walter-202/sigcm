<?php

declare(strict_types=1);

namespace Walter\Inventory\Console;

use Illuminate\Console\Command;
use Walter\Inventory\Events\LowStockDetected;
use Walter\Inventory\Queries\InventoryAlertQuery;

final class CheckInventoryAlertsCommand extends Command
{
    protected $signature = 'inventory:check-alerts {--tenant= : ID de sede/tenant} {--days= : Días de aviso de vencimiento}';

    protected $description = 'Inspecciona stock bajo, vencidos y próximos a vencer, y dispara eventos de alerta.';

    public function handle(InventoryAlertQuery $query): int
    {
        $tenantOpt = $this->option('tenant');
        $tenantId = is_numeric($tenantOpt) ? (int) $tenantOpt : null;

        $daysOpt = $this->option('days');
        $warningDays = is_numeric($daysOpt) ? (int) $daysOpt : null;

        $summary = $query->summary($tenantId, $warningDays);

        foreach ($query->lowStock($tenantId)->get() as $item) {
            LowStockDetected::dispatch($item);
        }

        $this->info(sprintf(
            'Alertas de inventario: %d stock bajo, %d agotados, %d vencidos, %d por vencer.',
            $summary->lowStockCount,
            $summary->outOfStockCount,
            $summary->expiredCount,
            $summary->expiringSoonCount,
        ));

        return self::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace Walter\Inventory;

use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Walter\Inventory\Console\CheckInventoryAlertsCommand;
use Walter\Inventory\Queries\InventoryAlertQuery;
use Walter\Inventory\Services\InventoryService;

final class InventoryServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('inventory')
            ->hasConfigFile('inventory')
            ->hasTranslations()
            ->hasMigrations([
                '0001_01_01_000001_create_inventory_tables',
            ])
            ->hasCommand(CheckInventoryAlertsCommand::class);
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(InventoryService::class);
        $this->app->singleton(InventoryAlertQuery::class);
    }

    public function packageBooted(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }
}

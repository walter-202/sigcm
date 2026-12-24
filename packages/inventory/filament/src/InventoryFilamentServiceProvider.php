<?php

declare(strict_types=1);

namespace Walter\Inventory\Filament;

use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class InventoryFilamentServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('inventory-filament')
            ->hasTranslations();
    }
}

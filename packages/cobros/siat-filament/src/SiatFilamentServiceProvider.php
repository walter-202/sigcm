<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Filament;

use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class SiatFilamentServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('cobros-siat-filament')
            ->hasConfigFile('cobros-siat-filament')
            ->hasTranslations()
            ->hasViews('cobros-siat-filament');
    }
}

<?php

declare(strict_types=1);

namespace Walter\Waitlist\Filament;

use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class WaitlistFilamentServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('waitlist-filament')
            ->hasTranslations();
    }
}

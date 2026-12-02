<?php

declare(strict_types=1);

namespace BookingSlots\FilamentKit;

use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

/** Esqueleto. Los componentes (defaults, columnas, campos) se agregan según el issue #55 de sigcm. */
class FilamentKitServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package->name('booking-slots-kit');
    }
}

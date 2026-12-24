<?php

declare(strict_types=1);

namespace Walter\WhatsApp\Filament;

use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class WhatsAppFilamentServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('whatsapp-filament')
            ->hasTranslations()
            ->hasViews('whatsapp-filament');
    }
}

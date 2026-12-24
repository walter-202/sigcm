<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill\Filament;

use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class VoiceFormFillFilamentServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('voice-form-fill-filament')
            ->hasTranslations();
    }
}

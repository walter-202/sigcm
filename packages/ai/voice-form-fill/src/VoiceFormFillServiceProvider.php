<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill;

use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Walter\VoiceFormFill\Contracts\FormCatalog;
use Walter\VoiceFormFill\Engine\ProposalSanitizer;
use Walter\VoiceFormFill\Laravel\ArrayFormCatalog;

final class VoiceFormFillServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('voice-form-fill')
            ->hasConfigFile('voice-form-fill')
            ->hasTranslations()
            ->hasViews('voice-form-fill');
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(FormCatalog::class, static fn (): ArrayFormCatalog => new ArrayFormCatalog);
        $this->app->singleton(
            ProposalSanitizer::class,
            static fn (): ProposalSanitizer => new ProposalSanitizer(
                minConfidence: (float) config('voice-form-fill.min_confidence', 0.0),
            ),
        );
    }
}

<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat;

use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Walter\Cobros\Siat\Services\SiatInvoiceService;
use Walter\Cobros\Siat\Support\SiatCredentialRepository;
use Walter\Cobros\Support\CredentialStore;

/**
 * Provider de facturación electrónica SIAT Bolivia sobre `walter-202/laravel-cobros`.
 */
final class SiatServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('cobros-siat')
            ->hasConfigFile('cobros-siat')
            ->hasTranslations()
            ->hasMigrations([
                '0001_01_01_000001_create_cobros_siat_invoices_table',
            ]);
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(
            SiatCredentialRepository::class,
            static fn ($app): SiatCredentialRepository => new SiatCredentialRepository(
                $app->make(CredentialStore::class),
            ),
        );

        $this->app->singleton(
            SiatInvoiceService::class,
            static fn ($app): SiatInvoiceService => new SiatInvoiceService(
                $app->make(SiatCredentialRepository::class),
            ),
        );
    }

    public function packageBooted(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }
}

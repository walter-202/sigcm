<?php

declare(strict_types=1);

namespace Walter\WhatsApp;

use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Walter\WhatsApp\Channels\WhatsAppChannel;
use Walter\WhatsApp\Contracts\TenantResolver;
use Walter\WhatsApp\Http\WhatsAppClient;
use Walter\WhatsApp\Support\WhatsAppCredentialRepository;

final class WhatsAppServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('whatsapp')
            ->hasConfigFile('whatsapp')
            ->hasTranslations()
            ->hasMigrations([
                '0001_01_01_000001_create_whatsapp_credentials_table',
            ]);
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(WhatsAppClient::class);
        $this->app->singleton(WhatsAppCredentialRepository::class);
        $this->app->singleton(WhatsAppChannel::class, static function ($app): WhatsAppChannel {
            $resolver = $app->bound(TenantResolver::class) ? $app->make(TenantResolver::class) : null;

            return new WhatsAppChannel(
                $app->make(WhatsAppClient::class),
                $app->make(WhatsAppCredentialRepository::class),
                $resolver,
            );
        });
    }

    public function packageBooted(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }
}

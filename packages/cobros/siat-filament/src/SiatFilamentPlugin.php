<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Filament;

use Closure;
use Filament\Contracts\Plugin;
use Filament\Panel;
use UnitEnum;
use Walter\Cobros\Siat\Filament\Pages\SiatCredentialsPage;
use Walter\Cobros\Siat\Filament\Resources\SiatInvoices\SiatInvoiceResource;

/**
 * Plugin Filament 5 para facturación electrónica SIAT Bolivia.
 */
class SiatFilamentPlugin implements Plugin
{
    private bool $readOnlyBySite = false;

    protected string|UnitEnum|Closure|null $navigationGroup = null;

    /** @var (Closure(): array<int, string>)|null */
    protected ?Closure $siteOptionsResolver = null;

    /** @var (Closure(): ?int)|null */
    protected ?Closure $currentSiteResolver = null;

    /** @var (Closure(mixed): bool)|null */
    protected ?Closure $credentialsAuthorizer = null;

    /** @var (Closure(mixed): bool)|null */
    protected ?Closure $invoicesAuthorizer = null;

    public static function make(): static
    {
        return app(static::class);
    }

    /** Limita el panel a registros locales de una sede, sin operaciones fiscales. */
    public function readOnlyBySite(): static
    {
        $this->readOnlyBySite = true;

        return $this;
    }

    public function isReadOnlyBySite(): bool
    {
        return $this->readOnlyBySite;
    }

    public function getId(): string
    {
        return 'filament-cobros-siat';
    }

    public function navigationGroup(string|UnitEnum|Closure|null $group): static
    {
        $this->navigationGroup = $group;

        return $this;
    }

    public function getNavigationGroup(): string|UnitEnum|null
    {
        return $this->navigationGroup instanceof Closure
            ? ($this->navigationGroup)()
            : $this->navigationGroup;
    }

    /**
     * @param  Closure(): array<int, string>  $resolver
     */
    public function siteOptionsResolver(Closure $resolver): static
    {
        $this->siteOptionsResolver = $resolver;

        return $this;
    }

    /**
     * @return array<int, string>
     */
    public function resolveSiteOptions(): array
    {
        if ($this->siteOptionsResolver === null) {
            return [];
        }

        return ($this->siteOptionsResolver)();
    }

    /**
     * @param  Closure(): ?int  $resolver
     */
    public function currentSiteResolver(Closure $resolver): static
    {
        $this->currentSiteResolver = $resolver;

        return $this;
    }

    public function resolveCurrentSiteId(): ?int
    {
        if ($this->currentSiteResolver === null) {
            return null;
        }

        return ($this->currentSiteResolver)();
    }

    /**
     * @param  Closure(mixed): bool  $authorizer
     */
    public function authorizeCredentialsUsing(Closure $authorizer): static
    {
        $this->credentialsAuthorizer = $authorizer;

        return $this;
    }

    public function canManageCredentials(mixed $user): bool
    {
        if ($this->readOnlyBySite) {
            return false;
        }

        if ($this->credentialsAuthorizer !== null) {
            return (bool) ($this->credentialsAuthorizer)($user);
        }

        return $user !== null;
    }

    /**
     * @param  Closure(mixed): bool  $authorizer
     */
    public function authorizeInvoicesUsing(Closure $authorizer): static
    {
        $this->invoicesAuthorizer = $authorizer;

        return $this;
    }

    public function canViewInvoices(mixed $user): bool
    {
        if ($this->invoicesAuthorizer !== null) {
            return (bool) ($this->invoicesAuthorizer)($user);
        }

        return ! $this->readOnlyBySite && $user !== null;
    }

    public function register(Panel $panel): void
    {
        $panel->resources([SiatInvoiceResource::class]);

        if (! $this->readOnlyBySite) {
            $panel->pages([SiatCredentialsPage::class]);
        }
    }

    public function boot(Panel $panel): void {}
}

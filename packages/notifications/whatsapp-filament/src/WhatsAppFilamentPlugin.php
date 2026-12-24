<?php

declare(strict_types=1);

namespace Walter\WhatsApp\Filament;

use Closure;
use Filament\Contracts\Plugin;
use Filament\Panel;
use UnitEnum;
use Walter\WhatsApp\Filament\Pages\WhatsAppSettingsPage;

class WhatsAppFilamentPlugin implements Plugin
{
    protected string|UnitEnum|Closure|null $navigationGroup = null;

    /** @var (Closure(): array<int, string>)|null */
    protected ?Closure $siteOptionsResolver = null;

    /** @var (Closure(): ?int)|null */
    protected ?Closure $currentSiteResolver = null;

    /** @var (Closure(mixed): bool)|null */
    protected ?Closure $authorizer = null;

    public static function make(): static
    {
        return app(static::class);
    }

    public function getId(): string
    {
        return 'filament-whatsapp';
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
        return $this->siteOptionsResolver !== null ? ($this->siteOptionsResolver)() : [];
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
        return $this->currentSiteResolver !== null ? ($this->currentSiteResolver)() : null;
    }

    /**
     * @param  Closure(mixed): bool  $authorizer
     */
    public function authorizeUsing(Closure $authorizer): static
    {
        $this->authorizer = $authorizer;

        return $this;
    }

    public function canManage(mixed $user): bool
    {
        return $this->authorizer !== null ? (bool) ($this->authorizer)($user) : $user !== null;
    }

    public function register(Panel $panel): void
    {
        $panel->pages([WhatsAppSettingsPage::class]);
    }

    public function boot(Panel $panel): void {}
}

<?php

declare(strict_types=1);

namespace Walter\Inventory\Filament;

use Closure;
use Filament\Contracts\Plugin;
use Filament\Panel;
use UnitEnum;
use Walter\Inventory\Filament\Resources\InventoryItems\InventoryItemResource;
use Walter\Inventory\Filament\Widgets\InventoryAlertsWidget;

class InventoryFilamentPlugin implements Plugin
{
    protected string|UnitEnum|Closure|null $navigationGroup = null;

    /** @var (Closure(mixed): bool)|null */
    protected ?Closure $authorizer = null;

    /** @var (Closure(): ?int)|null */
    protected ?Closure $currentSiteResolver = null;

    protected bool $registerWidget = true;

    public static function make(): static
    {
        return app(static::class);
    }

    public function getId(): string
    {
        return 'filament-inventory';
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
     * @param  Closure(mixed): bool  $authorizer
     */
    public function authorizeUsing(Closure $authorizer): static
    {
        $this->authorizer = $authorizer;

        return $this;
    }

    public function canAccess(mixed $user): bool
    {
        return $this->authorizer !== null ? (bool) ($this->authorizer)($user) : $user !== null;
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

    public function alertsWidget(bool $enabled = true): static
    {
        $this->registerWidget = $enabled;

        return $this;
    }

    public function register(Panel $panel): void
    {
        $panel->resources([InventoryItemResource::class]);

        if ($this->registerWidget) {
            $panel->widgets([InventoryAlertsWidget::class]);
        }
    }

    public function boot(Panel $panel): void {}
}

<?php

declare(strict_types=1);

namespace Walter\Waitlist\Filament;

use Closure;
use Filament\Actions\Action;
use Filament\Contracts\Plugin;
use Filament\Panel;
use Filament\Tables\Table;
use UnitEnum;
use Walter\Waitlist\Filament\Resources\WaitlistEntries\WaitlistEntryResource;
use Walter\Waitlist\Models\WaitlistEntry;

class WaitlistFilamentPlugin implements Plugin
{
    protected string|UnitEnum|Closure|null $navigationGroup = null;

    /** @var (Closure(mixed): bool)|null */
    protected ?Closure $authorizer = null;

    /** @var (Closure(WaitlistEntry): string)|null */
    protected ?Closure $subscriberLabelResolver = null;

    /** @var (Closure(): ?int)|null */
    protected ?Closure $currentSiteResolver = null;

    /** @param Closure(): ?int $resolver */
    public function currentSiteResolver(Closure $resolver): static
    {
        $this->currentSiteResolver = $resolver;

        return $this;
    }

    public function resolveCurrentSiteId(): ?int
    {
        return $this->currentSiteResolver !== null ? ($this->currentSiteResolver)() : null;
    }

    public static function make(): static
    {
        return app(static::class);
    }

    public function getId(): string
    {
        return 'filament-waitlist';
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
     * @param  Closure(WaitlistEntry): string  $resolver
     */
    public function subscriberLabelUsing(Closure $resolver): static
    {
        $this->subscriberLabelResolver = $resolver;

        return $this;
    }

    public function formatSubscriber(WaitlistEntry $entry): string
    {
        if ($this->subscriberLabelResolver !== null) {
            return (string) ($this->subscriberLabelResolver)($entry);
        }

        return "{$entry->subscriber_type}#{$entry->subscriber_id}";
    }

    /** @var (Closure(): Action)|null */
    private ?Closure $bookingAction = null;

    /** @param Closure(): Action $factory */
    public function bookingActionUsing(Closure $factory): static
    {
        $this->bookingAction = $factory;

        return $this;
    }

    public function makeBookingAction(): ?Action
    {
        return $this->bookingAction === null ? null : ($this->bookingAction)();
    }

    /** @var (Closure(Table): Table)|null */
    private ?Closure $tableConfigurator = null;

    /** @param Closure(Table): Table $configure */
    public function configureTableUsing(Closure $configure): static
    {
        $this->tableConfigurator = $configure;

        return $this;
    }

    public function configureTable(Table $table): Table
    {
        return $this->tableConfigurator === null ? $table : ($this->tableConfigurator)($table);
    }

    public function register(Panel $panel): void
    {
        $panel->resources([WaitlistEntryResource::class]);
    }

    public function boot(Panel $panel): void {}
}

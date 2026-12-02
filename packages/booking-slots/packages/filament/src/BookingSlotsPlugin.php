<?php

declare(strict_types=1);

namespace BookingSlots\Filament;

use Closure;
use Filament\Contracts\Plugin;
use Filament\Panel;
use Filament\Support\Concerns\EvaluatesClosures;

/**
 * Configuración por panel. Ejemplo (sigcm, multi-sede):
 *
 *   BookingSlotsPlugin::make()
 *       ->defaultSlotDuration(30)
 *       ->allowedDurations([15, 30, 45])
 *       ->timezone(fn () => auth()->user()?->sede?->timezone ?? 'America/La_Paz')
 *       ->tenantResolver(fn () => Filament::getTenant()?->getKey() ?? session('sede_id'))
 */
class BookingSlotsPlugin implements Plugin
{
    use EvaluatesClosures;

    protected int|Closure|null $defaultSlotDuration = null;

    /** @var array<int>|Closure|null */
    protected array|Closure|null $allowedDurations = null;

    protected string|Closure|null $timezone = null;

    protected int|Closure|null $minLeadMinutes = null;

    protected ?Closure $tenantResolver = null;

    public function getId(): string
    {
        return 'booking-slots';
    }

    public static function make(): static
    {
        return app(static::class);
    }

    public static function get(): static
    {
        /** @var static $plugin */
        $plugin = filament(app(static::class)->getId());

        return $plugin;
    }

    /** Plugin activo en el panel actual, o null fuera de un panel (consola, colas). */
    public static function current(): ?static
    {
        $panel = filament()->getCurrentPanel();

        if ($panel === null || ! $panel->hasPlugin('booking-slots')) {
            return null;
        }

        /** @var static $plugin */
        $plugin = $panel->getPlugin('booking-slots');

        return $plugin;
    }

    public function register(Panel $panel): void {}

    public function boot(Panel $panel): void {}

    public function defaultSlotDuration(int|Closure|null $minutes): static
    {
        $this->defaultSlotDuration = $minutes;

        return $this;
    }

    /** @param array<int>|Closure|null $minutes */
    public function allowedDurations(array|Closure|null $minutes): static
    {
        $this->allowedDurations = $minutes;

        return $this;
    }

    public function timezone(string|Closure|null $timezone): static
    {
        $this->timezone = $timezone;

        return $this;
    }

    public function minLeadMinutes(int|Closure|null $minutes): static
    {
        $this->minLeadMinutes = $minutes;

        return $this;
    }

    /** Devuelve el scope (sede, clínica, tenant) activo. */
    public function tenantResolver(?Closure $resolver): static
    {
        $this->tenantResolver = $resolver;

        return $this;
    }

    public function getDefaultSlotDuration(): int
    {
        return (int) ($this->evaluate($this->defaultSlotDuration) ?? config('booking-slots.default_slot_duration', 30));
    }

    /** @return list<int> */
    public function getAllowedDurations(): array
    {
        $value = $this->evaluate($this->allowedDurations) ?? config('booking-slots.allowed_durations', []);

        return array_values(array_map('intval', (array) $value));
    }

    public function getTimezone(): string
    {
        return (string) ($this->evaluate($this->timezone) ?? config('booking-slots.timezone', 'UTC'));
    }

    public function getMinLeadMinutes(): int
    {
        return (int) ($this->evaluate($this->minLeadMinutes) ?? config('booking-slots.min_lead_minutes', 0));
    }

    public function resolveTenant(): int|string|null
    {
        $tenant = $this->evaluate($this->tenantResolver);

        return is_int($tenant) || is_string($tenant) ? $tenant : null;
    }
}

<?php

declare(strict_types=1);

namespace BookingSlots\Filament;

use BookingSlots\Filament\Resources\ScheduleExceptionResource;
use BookingSlots\Filament\Resources\ScheduleResource;
use BookingSlots\Filament\Resources\ServiceDurationResource;
use Closure;
use Filament\Contracts\Plugin;
use Filament\Panel;
use Filament\Support\Concerns\EvaluatesClosures;

/**
 * Configuración por panel. Todos los valores aceptan closures, para que una app multi-sede
 * los resuelva por usuario o por tenant en tiempo de ejecución.
 *
 *   BookingSlotsPlugin::make()
 *       ->defaultSlotDuration(30)
 *       ->allowedDurations([30, 45])
 *       ->timezone(fn () => auth()->user()?->sede?->timezone ?? 'America/La_Paz')
 *       ->tenantResolver(fn () => Filament::getTenant()?->getKey())
 *       ->schedules()      // CRUD de horarios (opcional)
 *       ->holidays();      // CRUD de feriados y excepciones (opcional)
 *
 * Los recursos son opcionales: una app que ya tiene sus pantallas de horarios no llama a
 * `schedules()`/`holidays()` y sigue usando el campo `SlotPicker` con sus propios adaptadores.
 */
class BookingSlotsPlugin implements Plugin
{
    use EvaluatesClosures;

    public const ID = 'booking-slots';

    protected int|Closure|null $defaultSlotDuration = null;

    /** @var array<int>|Closure|null */
    protected array|Closure|null $allowedDurations = null;

    protected string|Closure|null $timezone = null;

    protected int|Closure|null $minLeadMinutes = null;

    protected ?Closure $tenantResolver = null;

    protected bool|Closure $hasSchedules = false;

    protected bool|Closure $hasHolidays = false;

    protected bool|Closure $hasServiceDurations = false;

    public function getId(): string
    {
        return self::ID;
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

    /** Plugin activo en el panel actual, o null fuera de un panel (consola, colas, tests). */
    public static function current(): ?static
    {
        $panel = filament()->getCurrentPanel();

        if ($panel === null || ! $panel->hasPlugin(self::ID)) {
            return null;
        }

        /** @var static $plugin */
        $plugin = $panel->getPlugin(self::ID);

        return $plugin;
    }

    public function register(Panel $panel): void
    {
        $panel->resources($this->getResources());
    }

    public function boot(Panel $panel): void {}

    /** @return array<class-string> */
    public function getResources(): array
    {
        $resources = [];

        if ((bool) $this->evaluate($this->hasSchedules)) {
            $resources[] = ScheduleResource::class;
        }

        if ((bool) $this->evaluate($this->hasHolidays)) {
            $resources[] = ScheduleExceptionResource::class;
        }

        if ((bool) $this->evaluate($this->hasServiceDurations)) {
            $resources[] = ServiceDurationResource::class;
        }

        return $resources;
    }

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

    /** Registra el CRUD de horarios semanales. */
    public function schedules(bool|Closure $condition = true): static
    {
        $this->hasSchedules = $condition;

        return $this;
    }

    /** Registra el CRUD de feriados, ausencias y excepciones. */
    public function holidays(bool|Closure $condition = true): static
    {
        $this->hasHolidays = $condition;

        return $this;
    }

    /** Registra el CRUD de duraciones por servicio. */
    public function serviceDurations(bool|Closure $condition = true): static
    {
        $this->hasServiceDurations = $condition;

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

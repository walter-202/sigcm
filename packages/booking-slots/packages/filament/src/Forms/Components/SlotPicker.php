<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Forms\Components;

use BookingSlots\Core\Data\AvailabilityQuery;
use BookingSlots\Core\Data\Slot;
use BookingSlots\Core\Enums\SlotStatus;
use BookingSlots\Core\Services\SlotFinder;
use BookingSlots\Filament\BookingSlotsPlugin;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Forms\Components\ToggleButtons;

/**
 * Selector de turnos: botones con los slots del día. Guarda el inicio en UTC ISO (Slot::key()).
 * Ocupados y pasados se muestran deshabilitados. Toma duración, zona y tenant del plugin del panel,
 * o de config fuera de un panel.
 *
 *   SlotPicker::make('starts_at')
 *       ->resource(fn (Get $get) => $get('doctor_id'))
 *       ->date(fn (Get $get) => $get('date'))
 *       ->duration(fn (Get $get) => Service::find($get('service_id'))?->duration_minutes)
 *       ->ignoreBooking(fn (?Appointment $record) => $record?->getKey())
 */
class SlotPicker extends ToggleButtons
{
    protected int|string|Closure|null $resource = null;

    protected int|string|Closure|null $scope = null;

    protected bool $hasScope = false;

    protected string|Closure|null $date = null;

    protected int|Closure|null $duration = null;

    protected string|Closure|null $slotTimezone = null;

    protected int|string|Closure|null $ignoreBooking = null;

    /** @var array<string, list<Slot>> */
    protected array $slotCache = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('booking-slots::booking.slot_picker.label'));
        $this->inline();
        $this->live();
        $this->options(fn (SlotPicker $component): array => $component->getSlotOptions());
        $this->disableOptionWhen(fn (string $value, SlotPicker $component): bool => ! $component->isSlotBookable($value));
    }

    public function resource(int|string|Closure|null $resource): static
    {
        $this->resource = $resource;

        return $this;
    }

    /** Fija el scope; si no se llama, se usa el tenantResolver del plugin. */
    public function scope(int|string|Closure|null $scope): static
    {
        $this->scope = $scope;
        $this->hasScope = true;

        return $this;
    }

    public function date(string|Closure|null $date): static
    {
        $this->date = $date;

        return $this;
    }

    public function duration(int|Closure|null $minutes): static
    {
        $this->duration = $minutes;

        return $this;
    }

    public function slotTimezone(string|Closure|null $timezone): static
    {
        $this->slotTimezone = $timezone;

        return $this;
    }

    public function ignoreBooking(int|string|Closure|null $bookingId): static
    {
        $this->ignoreBooking = $bookingId;

        return $this;
    }

    public function getQuery(): ?AvailabilityQuery
    {
        $resource = $this->evaluate($this->resource);
        $date = $this->evaluate($this->date);

        if ((! is_int($resource) && ! is_string($resource)) || $resource === '' || ! is_string($date) || $date === '') {
            return null;
        }

        $plugin = BookingSlotsPlugin::current();
        $scope = $this->hasScope ? $this->evaluate($this->scope) : $plugin?->resolveTenant();

        return new AvailabilityQuery(
            resourceId: $resource,
            scopeId: is_int($scope) || is_string($scope) ? $scope : null,
            date: CarbonImmutable::parse($date)->format('Y-m-d'),
            durationMinutes: (int) ($this->evaluate($this->duration) ?? $plugin?->getDefaultSlotDuration() ?? config('booking-slots.default_slot_duration', 30)),
            timezone: $this->getSlotTimezone(),
            minLeadMinutes: $plugin?->getMinLeadMinutes() ?? (int) config('booking-slots.min_lead_minutes', 0),
        );
    }

    public function getSlotTimezone(): string
    {
        return (string) ($this->evaluate($this->slotTimezone) ?? BookingSlotsPlugin::current()?->getTimezone() ?? config('booking-slots.timezone', 'UTC'));
    }

    /** @return list<Slot> */
    public function getSlots(): array
    {
        $query = $this->getQuery();

        if ($query === null) {
            return [];
        }

        $ignore = $this->evaluate($this->ignoreBooking);
        $cacheKey = serialize([$query, $ignore]);

        return $this->slotCache[$cacheKey] ??= app(SlotFinder::class)->slots($query, is_int($ignore) || is_string($ignore) ? $ignore : null);
    }

    /** @return array<string, string> */
    public function getSlotOptions(): array
    {
        $timezone = $this->getSlotTimezone();
        $options = [];

        foreach ($this->getSlots() as $slot) {
            $label = $slot->range->start->setTimezone($timezone)->format('H:i');

            if (! $slot->isBookable()) {
                $label .= ' · '.__('booking-slots::booking.slot_picker.'.($slot->status === SlotStatus::Full ? 'full' : 'past'));
            }

            $options[$slot->key()] = $label;
        }

        return $options;
    }

    public function isSlotBookable(string $key): bool
    {
        foreach ($this->getSlots() as $slot) {
            if ($slot->key() === $key) {
                return $slot->isBookable();
            }
        }

        return false;
    }
}

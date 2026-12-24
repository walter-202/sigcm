<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Forms\Components;

use BookingSlots\Core\Data\AvailabilityQuery;
use BookingSlots\Core\Data\Slot;
use BookingSlots\Core\Enums\SlotStatus;
use BookingSlots\Core\Services\SlotFinder;
use BookingSlots\Filament\BookingSlotsPlugin;
use BookingSlots\Filament\Forms\Components\SlotPicker\AvailableSlotRule;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Contracts\HasEmbeddedView;
use Filament\Support\Enums\VerticalAlignment;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Selector de turno: fecha + grilla con los slots de ese día.
 *
 * Guarda el inicio del slot en **UTC** (ISO 8601, la clave de `Slot::key()`), la misma
 * semántica que el motor y que una columna `timestamptz`.
 *
 *   SlotPicker::make('starts_at')
 *       ->resource(fn (Get $get) => $get('doctor_id'))
 *       ->dateField('date')              // campo hermano con la fecha (Y-m-d)
 *       ->durationService(fn (Get $get) => $get('service_id'))
 *       ->ignoreBooking(fn (?Appointment $record) => $record?->getKey());
 *
 * Los slots ocupados y los pasados se ven deshabilitados **y** se rechazan en la validación
 * del servidor; el mensaje de error trae los próximos horarios libres como sugerencia.
 */
class SlotPicker extends Field implements HasEmbeddedView
{
    protected int|string|Closure|null $resource = null;

    protected int|string|Closure|null $scope = null;

    protected bool $hasScope = false;

    protected string|Closure|null $date = null;

    protected string|Closure|null $dateField = null;

    protected int|Closure|null $duration = null;

    protected int|string|Closure|null $durationService = null;

    protected bool|Closure $resolvesDurationFromService = true;

    protected string|Closure|null $slotTimezone = null;

    protected int|string|Closure|null $ignoreBooking = null;

    protected int|Closure $suggestionLimit = 3;

    protected int|Closure $suggestionMaxDays = 14;

    protected bool|Closure $shouldShowSuggestions = true;

    /** @var array<string, list<Slot>> */
    protected array $slotCache = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('booking-slots::booking.slot_picker.label'));

        $this->rule(fn (SlotPicker $component): AvailableSlotRule => new AvailableSlotRule($component));
        $this->validationAttribute(function (SlotPicker $component): string {
            $label = $component->getLabel();

            return $label instanceof Htmlable ? strip_tags($label->toHtml()) : (string) ($label ?? $component->getName());
        });
    }

    public function resource(int|string|Closure|null $resource): static
    {
        $this->resource = $resource;

        return $this;
    }

    /** Fija el ámbito (sede); si no se llama, se usa el `tenantResolver` del plugin. */
    public function scope(int|string|Closure|null $scope): static
    {
        $this->scope = $scope;
        $this->hasScope = true;

        return $this;
    }

    /** Fecha fija (o closure) cuando no hay un campo de fecha en el formulario. */
    public function date(string|Closure|null $date): static
    {
        $this->date = $date;

        return $this;
    }

    /** Nombre del campo hermano que guarda la fecha: el selector de fecha lo lee y lo escribe. */
    public function dateField(string|Closure|null $field): static
    {
        $this->dateField = $field;

        return $this;
    }

    /** Duración en minutos; si se omite, manda el plugin. */
    public function duration(int|Closure|null $minutes): static
    {
        $this->duration = $minutes;

        return $this;
    }

    /**
     * Servicio cuya duración tiene prioridad (servicio > recurso > plugin).
     * Debe implementar `getKey()` y exponer la duración con `duration_minutes` o `minutes`.
     */
    public function durationService(int|string|Closure|null $serviceId): static
    {
        $this->durationService = $serviceId;

        return $this;
    }

    /** Apaga la búsqueda de duración en el modelo del servicio. */
    public function withoutServiceDuration(): static
    {
        $this->resolvesDurationFromService = false;

        return $this;
    }

    public function slotTimezone(string|Closure|null $timezone): static
    {
        $this->slotTimezone = $timezone;

        return $this;
    }

    /** Turno que se está editando: no cuenta como ocupado. */
    public function ignoreBooking(int|string|Closure|null $bookingId): static
    {
        $this->ignoreBooking = $bookingId;

        return $this;
    }

    public function suggestions(int|Closure $limit = 3, int|Closure $maxDays = 14): static
    {
        $this->suggestionLimit = $limit;
        $this->suggestionMaxDays = $maxDays;

        return $this;
    }

    public function withoutSuggestions(): static
    {
        $this->shouldShowSuggestions = false;

        return $this;
    }

    public function getSlotTimezone(): string
    {
        return (string) (
            $this->evaluate($this->slotTimezone)
            ?? BookingSlotsPlugin::current()?->getTimezone()
            ?? config('booking-slots.timezone', 'UTC')
        );
    }

    public function getScope(): int|string|null
    {
        $scope = $this->hasScope
            ? $this->evaluate($this->scope)
            : BookingSlotsPlugin::current()?->resolveTenant();

        return is_int($scope) || is_string($scope) ? $scope : null;
    }

    public function getResourceId(): int|string|null
    {
        $resource = $this->evaluate($this->resource);

        return (is_int($resource) || is_string($resource)) && $resource !== '' ? $resource : null;
    }

    public function getDateFieldName(): ?string
    {
        $name = $this->evaluate($this->dateField);

        return is_string($name) && $name !== '' ? $name : null;
    }

    public function hasDateField(): bool
    {
        return $this->getDateFieldName() !== null;
    }

    public function getDateStatePath(): ?string
    {
        $name = $this->getDateFieldName();

        return $name === null ? null : $this->resolveRelativeStatePath($name);
    }

    public function getSelectedDate(): ?string
    {
        $date = $this->evaluate($this->date);

        if ($date instanceof \DateTimeInterface) {
            return $date->format('Y-m-d');
        }

        if (! is_string($date) || trim($date) === '') {
            $date = $this->getDateFieldValue();
        }

        if (! is_string($date) || trim($date) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($date, $this->getSlotTimezone())->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    protected function getDateFieldValue(): mixed
    {
        $name = $this->getDateFieldName();

        if ($name === null) {
            return null;
        }

        return $this->makeGetUtility()($name);
    }

    public function getMinSelectableDate(): string
    {
        $lead = BookingSlotsPlugin::current()?->getMinLeadMinutes()
            ?? (int) config('booking-slots.min_lead_minutes', 0);

        return CarbonImmutable::now($this->getSlotTimezone())
            ->addMinutes($lead)
            ->format('Y-m-d');
    }

    public function getDurationMinutes(): int
    {
        $serviceDuration = $this->resolveServiceDuration();

        if ($serviceDuration !== null) {
            return $serviceDuration;
        }

        $duration = $this->evaluate($this->duration);

        if (is_int($duration) && $duration > 0) {
            return $duration;
        }

        return BookingSlotsPlugin::current()?->getDefaultSlotDuration()
            ?? (int) config('booking-slots.default_slot_duration', 30);
    }

    protected function resolveServiceDuration(): ?int
    {
        if (! (bool) $this->evaluate($this->resolvesDurationFromService)) {
            return null;
        }

        $service = $this->evaluate($this->durationService);

        if (is_int($service) || is_string($service)) {
            $service = $this->resolveServiceModel($service);
        }

        if (! is_object($service)) {
            return null;
        }

        foreach (['duration_minutes', 'minutes', 'duration'] as $attribute) {
            $value = data_get($service, $attribute);

            if (is_numeric($value) && (int) $value > 0) {
                return (int) $value;
            }
        }

        return null;
    }

    /**
     * Busca el modelo del servicio con la configuración del paquete. Sin configuración
     * (la app no publicó servicios) no se resuelve nada y manda la duración del plugin.
     */
    protected function resolveServiceModel(int|string $serviceId): ?object
    {
        /** @var class-string|null $model */
        $model = config('booking-slots.service_model');

        if (! is_string($model) || ! class_exists($model)) {
            return null;
        }

        return $model::query()->find($serviceId);
    }

    public function getQuery(): ?AvailabilityQuery
    {
        $resource = $this->getResourceId();
        $date = $this->getSelectedDate();

        if ($resource === null || $date === null) {
            return null;
        }

        return new AvailabilityQuery(
            resourceId: $resource,
            scopeId: $this->getScope(),
            date: $date,
            durationMinutes: $this->getDurationMinutes(),
            timezone: $this->getSlotTimezone(),
            minLeadMinutes: BookingSlotsPlugin::current()?->getMinLeadMinutes()
                ?? (int) config('booking-slots.min_lead_minutes', 0),
        );
    }

    /** @return list<Slot> */
    public function getSlots(): array
    {
        $query = $this->getQuery();

        if ($query === null) {
            return [];
        }

        $ignore = $this->getIgnoreBookingId();
        $cacheKey = implode('|', [$query->resourceId, $query->scopeId ?? '-', $query->date, $query->durationMinutes, $ignore ?? '-']);

        return $this->slotCache[$cacheKey] ??= app(SlotFinder::class)->slots($query, $ignore);
    }

    public function getIgnoreBookingId(): int|string|null
    {
        $ignore = $this->evaluate($this->ignoreBooking);

        return is_int($ignore) || is_string($ignore) ? $ignore : null;
    }

    /** @return list<Slot> */
    public function getSuggestions(): array
    {
        if (! (bool) $this->evaluate($this->shouldShowSuggestions)) {
            return [];
        }

        $query = $this->getQuery();

        if ($query === null) {
            return [];
        }

        return app(SlotFinder::class)->nextAvailable(
            $query,
            limit: (int) $this->evaluate($this->suggestionLimit),
            maxDays: (int) $this->evaluate($this->suggestionMaxDays),
            ignoreBookingId: $this->getIgnoreBookingId(),
        );
    }

    public function getSelectedKey(): ?string
    {
        $state = $this->getState();

        return is_string($state) && $state !== '' ? $state : null;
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

    /**
     * Slots tal como los pinta la vista.
     *
     * @return list<array{key: string, time: string, range: string, status: string, bookable: bool, selected: bool, label: string}>
     */
    public function getSlotButtons(): array
    {
        $timezone = $this->getSlotTimezone();
        $selected = $this->getSelectedKey();
        $buttons = [];

        foreach ($this->getSlots() as $slot) {
            $key = $slot->key();
            $isSelected = $selected === $key;
            $label = $slot->localLabel($timezone);

            if ($isSelected) {
                $label .= ', '.__('booking-slots::booking.slot_picker.selected');
            }

            if ($slot->status === SlotStatus::Full) {
                $label .= ', '.__('booking-slots::booking.slot_picker.full');
            }

            if ($slot->status === SlotStatus::Past) {
                $label .= ', '.__('booking-slots::booking.slot_picker.past');
            }

            $buttons[] = [
                'key' => $key,
                'time' => $slot->range->start->setTimezone($timezone)->format('H:i'),
                'range' => $slot->localLabel($timezone),
                'status' => $slot->status->value,
                'bookable' => $slot->isBookable(),
                'selected' => $isSelected,
                'label' => $label,
            ];
        }

        return $buttons;
    }

    public function hasNoSlots(): bool
    {
        return $this->getSlots() === [];
    }

    /**
     * Sugerencias visibles: las de los próximos días distintos del día mostrado, o las libres
     * del día cuando el turno elegido ya no lo está (carrera entre dos recepcionistas).
     *
     * @return list<array{key: string, label: string, date: string}>
     */
    public function getSuggestionButtons(): array
    {
        if (! (bool) $this->evaluate($this->shouldShowSuggestions)) {
            return [];
        }

        $timezone = $this->getSlotTimezone();
        $selected = $this->getSelectedKey();
        $selectedIsStale = $selected !== null && ! $this->isSlotBookable($selected) && $this->getSelectedSlotExists();

        $suggestions = [];

        foreach ($this->getSuggestions() as $slot) {
            $key = $slot->key();

            if ($key === $selected) {
                continue;
            }

            if (! $selectedIsStale && $slot->range->start->setTimezone($timezone)->format('Y-m-d') === $this->getSelectedDate()) {
                continue;
            }

            $suggestions[] = [
                'key' => $key,
                'label' => $slot->range->start->setTimezone($timezone)->format('d/m H:i'),
                'date' => $slot->range->start->setTimezone($timezone)->format('Y-m-d'),
            ];
        }

        return $suggestions;
    }

    /** ¿El valor guardado corresponde a un slot del día mostrado (aunque esté ocupado o pasado)? */
    public function getSelectedSlotExists(): bool
    {
        $selected = $this->getSelectedKey();

        if ($selected === null) {
            return false;
        }

        foreach ($this->getSlots() as $slot) {
            if ($slot->key() === $selected) {
                return true;
            }
        }

        return false;
    }

    public function getEmptyStateMessage(): string
    {
        if ($this->getResourceId() === null) {
            return __('booking-slots::booking.slot_picker.choose_resource');
        }

        if ($this->getSelectedDate() === null) {
            return __('booking-slots::booking.slot_picker.choose_date');
        }

        return __('booking-slots::booking.slot_picker.empty');
    }

    /** Selecciona un horario sugerido; el servidor comprueba que siga libre. */
    #[Exposed]
    public function selectSlot(string $key): void
    {
        if (! $this->isSlotBookable($key)) {
            return;
        }

        $this->state($key);
    }

    public function toEmbeddedHtml(): string
    {
        /** @var view-string $view */
        $view = 'booking-slots::slot-picker';

        $html = view($view, [
            'field' => $this,
            'id' => $this->getId(),
            'statePath' => $this->getStatePath(),
            'wireModel' => $this->applyStateBindingModifiers('wire:model'),
            'dateId' => $this->getId().'-date',
            'gridId' => $this->getId().'-slots',
            'buttons' => $this->getSlotButtons(),
            'suggestions' => $this->getSuggestionButtons(),
            'isDisabled' => $this->isDisabled(),
            'datePath' => $this->getDateStatePath(),
            'selected' => $this->getSelectedKey(),
            'selectedDate' => $this->getSelectedDate(),
            'minDate' => $this->getMinSelectableDate(),
            'dateLabel' => $this->getDateLabel(),
            'emptyState' => $this->getEmptyStateMessage(),
            'timezone' => $this->getSlotTimezone(),
        ])->render();

        return $this->wrapEmbeddedHtml($html, inlineLabelVerticalAlignment: VerticalAlignment::Start);
    }

    public function getDateLabel(): string
    {
        return (string) __('booking-slots::booking.slot_picker.date');
    }
}

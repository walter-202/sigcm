<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Forms\Components\SlotPicker;

use BookingSlots\Core\Exceptions\SlotNotAvailable;
use BookingSlots\Core\Services\SlotFinder;
use BookingSlots\Filament\Forms\Components\SlotPicker;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Throwable;

/**
 * Regla de validación del `SlotPicker`: el valor tiene que ser un slot libre del día pedido.
 *
 * Se valida en el servidor, no solo deshabilitando botones, porque el estado de un campo
 * Livewire se puede manipular y porque entre el render y el guardado alguien pudo tomar el
 * turno. Reutiliza `SlotFinder::assertBookable()`, así que el mensaje trae los próximos
 * horarios libres con el mismo formato que usa la app al reservar.
 */
final readonly class AvailableSlotRule implements ValidationRule
{
    public function __construct(private SlotPicker $field) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_string($value)) {
            $fail(__('booking-slots::booking.slot_picker.invalid'));

            return;
        }

        $query = $this->field->getQuery();

        if ($query === null) {
            $fail(__('booking-slots::booking.slot_picker.invalid'));

            return;
        }

        try {
            $start = CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            $fail(__('booking-slots::booking.slot_picker.invalid'));

            return;
        }

        try {
            app(SlotFinder::class)->assertBookable($query, $start, $this->field->getIgnoreBookingId());
        } catch (SlotNotAvailable $exception) {
            $fail($exception->getMessage());
        }
    }
}

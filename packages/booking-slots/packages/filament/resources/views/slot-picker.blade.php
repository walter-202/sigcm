@php
    $gridColumns = 'repeat(auto-fill, minmax(5.5rem, 1fr))';
@endphp

<div
    x-data="{
        selected: $wire.entangle(@js($statePath)),
        select(key) {
            if (@js($isDisabled)) {
                return;
            }

            this.selected = key;
        },
        handleKeydown(event) {
            const buttons = Array.from(this.$refs.grid.querySelectorAll('button[data-slot]:not([aria-disabled=true])'));
            const index = buttons.indexOf(document.activeElement);

            if (index === -1) {
                return;
            }

            const columns = getComputedStyle(this.$refs.grid).gridTemplateColumns.split(' ').length;
            let next = null;

            switch (event.key) {
                case 'ArrowRight':
                    next = buttons[index + 1];
                    break;
                case 'ArrowLeft':
                    next = buttons[index - 1];
                    break;
                case 'ArrowDown':
                    next = buttons[index + columns];
                    break;
                case 'ArrowUp':
                    next = buttons[index - columns];
                    break;
                case 'Home':
                    next = buttons[0];
                    break;
                case 'End':
                    next = buttons[buttons.length - 1];
                    break;
            }

            if (next) {
                event.preventDefault();
                next.focus();
            }
        },
    }"
    class="fi-fo-slot-picker"
    role="group"
    aria-labelledby="{{ $id }}-label"
>
    @if ($datePath)
        <div class="fi-fo-slot-picker-date">
            <label for="{{ $dateId }}" class="fi-fo-slot-picker-date-label">
                {{ $dateLabel }}
            </label>

            <input
                id="{{ $dateId }}"
                type="date"
                class="fi-input"
                value="{{ $selectedDate }}"
                min="{{ $minDate }}"
                @disabled($isDisabled)
                wire:model.live="{{ $datePath }}"
            />
        </div>
    @elseif ($selectedDate)
        <p class="fi-fo-slot-picker-date-fixed">
            <span class="fi-fo-slot-picker-date-label">{{ $dateLabel }}:</span>
            {{ $selectedDate }}
        </p>
    @endif

    @if ($buttons === [])
        <p class="fi-fo-slot-picker-empty" role="status">
            {{ $emptyState }}
        </p>
    @else
        <div
            id="{{ $gridId }}"
            x-ref="grid"
            class="fi-fo-slot-picker-grid"
            style="display: grid; gap: 0.5rem; grid-template-columns: {{ $gridColumns }};"
            role="radiogroup"
            aria-labelledby="{{ $id }}-label"
            x-on:keydown="handleKeydown($event)"
        >
            @foreach ($buttons as $button)
                @php
                    $isSelected = $selected === $button['key'];
                @endphp

                <button
                    type="button"
                    data-slot
                    class="fi-btn fi-fo-slot-picker-slot fi-fo-slot-picker-slot-{{ $button['status'] }}"
                    role="radio"
                    aria-checked="{{ $isSelected ? 'true' : 'false' }}"
                    aria-label="{{ $button['label'] }}"
                    tabindex="{{ $isSelected || ($selected === null && $loop->first) ? '0' : '-1' }}"
                    data-slot-status="{{ $button['status'] }}"
                    @if (! $button['bookable'] || $isDisabled)
                        aria-disabled="true"
                        disabled
                    @else
                        x-on:click="select(@js($button['key']))"
                    @endif
                >
                    <span class="fi-fo-slot-picker-slot-time">{{ $button['time'] }}</span>
                </button>
            @endforeach
        </div>

        <p class="fi-fo-slot-picker-timezone">
            {{ __('booking-slots::booking.slot_picker.timezone', ['timezone' => $timezone]) }}
        </p>
    @endif

    @if ($suggestions !== [])
        <div class="fi-fo-slot-picker-suggestions" role="status" aria-live="polite">
            <p class="fi-fo-slot-picker-suggestions-title">
                {{ __('booking-slots::booking.slot_picker.suggestions') }}
            </p>

            <div class="fi-fo-slot-picker-suggestions-list">
                @foreach ($suggestions as $suggestion)
                    <button
                        type="button"
                        class="fi-btn fi-fo-slot-picker-suggestion"
                        wire:click="callSchemaComponentMethod(@js($field->getKey()), 'selectSlot', { key: @js($suggestion['key']) })"
                        @disabled($isDisabled)
                    >
                        {{ $suggestion['label'] }}
                    </button>
                @endforeach
            </div>
        </div>
    @endif
</div>

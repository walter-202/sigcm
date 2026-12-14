@php
    $query = app(\App\Queries\RecepcionHoyQuery::class);
    $checkedInCount = $query->checkedInCountToday();
    $expiredCount = $query->expiredCountToday();
@endphp

<x-filament-panels::page>
    <div style="display: flex; flex-direction: column; gap: 1rem;">
        <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 0.75rem;">
            <x-filament::section compact style="flex: 1 1 12rem;">
                <div style="display: flex; align-items: center; justify-content: space-between; gap: 0.75rem;">
                    <span style="font-size: 0.875rem; font-weight: 500;">
                        {{ __('sigcm.reception_today.counters.in_room') }}
                    </span>
                    <x-filament::badge color="primary">
                        {{ $checkedInCount }}
                    </x-filament::badge>
                </div>
            </x-filament::section>

            <x-filament::section compact style="flex: 1 1 12rem;">
                <div style="display: flex; align-items: center; justify-content: space-between; gap: 0.75rem;">
                    <span style="font-size: 0.875rem; font-weight: 500;">
                        {{ __('sigcm.reception_today.counters.expired_today') }}
                    </span>
                    <x-filament::badge :color="$expiredCount > 0 ? 'warning' : 'gray'">
                        {{ $expiredCount }}
                    </x-filament::badge>
                </div>
            </x-filament::section>
        </div>

        {{ $this->table }}
    </div>
</x-filament-panels::page>

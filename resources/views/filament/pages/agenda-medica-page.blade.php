<x-filament-panels::page>
    {{ $this->filtersSchema }}

    @livewire(\App\Filament\Widgets\AgendaCalendarWidget::class, [
        'doctorId' => $doctorId,
        'statusFilter' => $statusFilter,
    ])
</x-filament-panels::page>

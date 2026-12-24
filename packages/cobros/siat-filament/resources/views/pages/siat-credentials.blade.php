<x-filament-panels::page>
    <div class="space-y-4">
        <div class="rounded-lg border p-4 text-sm">
            <p class="font-medium">
                {{ $hasStoredToken
                    ? __('cobros-siat-filament::messages.credentials.messages.token_configured')
                    : __('cobros-siat-filament::messages.credentials.messages.token_missing') }}
            </p>
            @if ($cuisSummary || $cufdSummary)
                <ul class="mt-2 space-y-1 text-xs opacity-80">
                    @if ($cuisSummary)
                        <li>{{ $cuisSummary }}</li>
                    @endif
                    @if ($cufdSummary)
                        <li>{{ $cufdSummary }}</li>
                    @endif
                </ul>
            @else
                <p class="mt-1 text-xs opacity-75">
                    {{ __('cobros-siat-filament::messages.credentials.messages.codes_pending') }}
                </p>
            @endif
        </div>

        <form wire:submit="save" class="space-y-6">
            {{ $this->form }}
        </form>
    </div>
</x-filament-panels::page>

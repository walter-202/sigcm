<x-filament-panels::page>
    <div class="space-y-4">
        <div class="rounded-lg border p-4 text-sm">
            <p class="font-medium">
                {{ $hasStoredToken
                    ? __('whatsapp-filament::messages.messages.token_configured')
                    : __('whatsapp-filament::messages.messages.token_missing') }}
            </p>
        </div>

        <form wire:submit="save" class="space-y-6">
            {{ $this->form }}
        </form>
    </div>
</x-filament-panels::page>

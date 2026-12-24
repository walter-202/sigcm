<x-filament-widgets::widget>
    <x-filament::section compact>
        <div class="sigcm-quick-bar">
            <div class="sigcm-quick-bar__intro">
                <h2 class="sigcm-quick-bar__title">
                    {{ $this->userName() ?: __('sigcm.dashboard.quick_actions.heading') }}
                </h2>
                <p class="sigcm-quick-bar__desc">
                    {{ __('sigcm.dashboard.quick_actions.description') }}
                </p>
            </div>

            <div class="sigcm-quick-bar__actions">
                @foreach ($this->shortcuts() as $item)
                    <x-filament::button
                        tag="a"
                        :href="$item['url']"
                        :icon="$item['icon']"
                        :color="$item['primary'] ? 'primary' : 'gray'"
                        :outlined="! $item['primary']"
                        size="sm"
                    >
                        {{ $item['label'] }}
                    </x-filament::button>
                @endforeach
            </div>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>

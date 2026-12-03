{{-- Selector de sede actual (#36). Solo lista las sedes del usuario. --}}
<div class="sigcm-site-switcher">
    <label for="sigcm-site-switcher" class="sigcm-site-switcher__label">
        {{ __('sedes.selector.label') }}
    </label>

    <select
        id="sigcm-site-switcher"
        wire:model.live="siteId"
        class="sigcm-site-switcher__select"
    >
        @if ($canSeeAll)
            <option value="">{{ __('sedes.selector.all') }}</option>
        @endif

        @foreach ($sites as $site)
            <option value="{{ $site->id }}">{{ $site->name }}</option>
        @endforeach
    </select>
</div>

<style>
    .sigcm-site-switcher {
        display: flex;
        align-items: center;
        gap: 0.5rem;
        margin-inline-start: 0.75rem;
    }

    .sigcm-site-switcher__label {
        font-size: 0.75rem;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.03em;
        opacity: 0.7;
        white-space: nowrap;
    }

    .sigcm-site-switcher__select {
        border-radius: 0.5rem;
        border: 1px solid rgb(209 213 219);
        background: #fff;
        padding: 0.25rem 0.5rem;
        font-size: 0.875rem;
        color: #111827;
    }

    .dark .sigcm-site-switcher__select {
        border-color: rgb(75 85 99);
        background: rgb(31 41 55);
        color: #f9fafb;
    }
</style>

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
        gap: 0.45rem;
        margin-inline-start: 0.5rem;
    }

    .sigcm-site-switcher__label {
        font-size: 0.75rem;
        font-weight: 500;
        opacity: 0.72;
        white-space: nowrap;
    }

    .sigcm-site-switcher__select {
        min-width: 0;
        max-width: 11.5rem;
        white-space: nowrap;
        text-overflow: ellipsis;
        border-radius: 0.5rem;
        border: 1px solid rgb(209 213 219);
        background-color: #fff;
        padding: 0.25rem 0.625rem;
        font-size: 0.8125rem;
        line-height: 1.35;
        color: #111827;
        cursor: pointer;
    }

    .dark .sigcm-site-switcher__select {
        border-color: rgb(75 85 99);
        background-color: rgb(31 41 55);
        color: #f9fafb;
    }

    @media (width < 640px) {
        .fi-topbar:has(> .sigcm-site-switcher) {
            flex-wrap: wrap;
            row-gap: 0.375rem;
            height: auto;
            min-height: 4rem;
            padding-block: 0.5rem;
        }

        .fi-topbar:has(> .sigcm-site-switcher) > .fi-topbar-end {
            flex: 1;
            min-width: 0;
            justify-content: flex-end;
            gap: 0.5rem;
        }

        .fi-topbar:has(> .sigcm-site-switcher) .fi-topbar-end > * {
            flex-shrink: 0;
        }

        .fi-topbar:has(> .sigcm-site-switcher) .fi-topbar-end > .fi-global-search-ctn {
            flex: 1;
            min-width: 0;
        }

        .sigcm-site-switcher {
            flex-basis: 100%;
            justify-content: flex-end;
            margin-inline-start: 0;
        }

        .sigcm-site-switcher__select {
            max-width: 100%;
            font-size: 0.8125rem;
        }
    }
</style>

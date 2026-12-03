@php
    use Livewire\Livewire;
@endphp

<div class="cobros-qr" wire:poll.3s="refreshPaymentStatus">
    @if ($completed)
        <x-filament::callout
            color="success"
            icon="heroicon-o-check-circle"
            :heading="__('cobros-filament::qr.messages.completed')"
            :description="$amount"
        />
    @endif

    <div class="cobros-qr__amount">
        <span class="cobros-qr__amount-label">{{ __('cobros-filament::qr.amount') }}</span>
        <span class="cobros-qr__amount-value">{{ $amount }}</span>
    </div>

    @unless ($completed)
        @if ($qrImageUrl)
            <div class="cobros-qr__image">
                <img src="{{ $qrImageUrl }}" alt="{{ __('cobros-filament::qr.image_alt') }}" loading="lazy" />
            </div>
        @else
            <x-filament::callout
                color="warning"
                icon="heroicon-o-clock"
                :heading="__('cobros-filament::qr.messages.pending_title')"
                :description="__('cobros-filament::qr.messages.pending_body')"
            />
        @endif
    @endunless

    <dl class="cobros-qr__meta">
        <div>
            <dt>{{ __('cobros-filament::qr.status') }}</dt>
            <dd>
                <x-filament::badge :color="$completed ? 'success' : 'gray'">
                    {{ $status ?? '—' }}
                </x-filament::badge>
            </dd>
        </div>
        <div>
            <dt>{{ __('cobros-filament::qr.expires_at') }}</dt>
            <dd>{{ $expiresAt ?? '—' }}</dd>
        </div>
    </dl>

    <div class="cobros-qr__actions">
        @if ($canRegenerate)
            <x-filament::button
                color="warning"
                icon="heroicon-o-arrow-path"
                wire:click="regenerate"
                wire:loading.attr="disabled"
                wire:target="regenerate"
            >
                {{ __('cobros-filament::qr.regenerate') }}
            </x-filament::button>

            <x-filament::button
                color="danger"
                icon="heroicon-o-x-circle"
                wire:click="voidPayment"
                wire:confirm="{{ __('cobros-filament::qr.confirm_void') }}"
                wire:loading.attr="disabled"
                wire:target="voidPayment"
            >
                {{ __('cobros-filament::qr.void') }}
            </x-filament::button>
        @endif
    </div>

    @if ($qrPayload && ! $completed)
        <details class="cobros-qr__payload">
            <summary>{{ __('cobros-filament::qr.payload_toggle') }}</summary>
            <code>{{ $qrPayload }}</code>
        </details>
    @endif
</div>

<style>
    .cobros-qr {
        display: flex;
        flex-direction: column;
        gap: 1rem;
        align-items: center;
        text-align: center;
    }

    .cobros-qr__amount {
        display: flex;
        flex-direction: column;
        gap: 0.25rem;
    }

    .cobros-qr__amount-label {
        font-size: 0.875rem;
        color: #6b7280;
    }

    .cobros-qr__amount-value {
        font-size: 1.75rem;
        font-weight: 600;
        color: #111827;
    }

    :is(.dark) .cobros-qr__amount-value {
        color: #f9fafb;
    }

    .cobros-qr__image img {
        width: min(18rem, 70vw);
        height: auto;
        border-radius: 0.75rem;
        border: 1px solid #e5e7eb;
        background: #fff;
        padding: 0.5rem;
    }

    .cobros-qr__meta {
        display: flex;
        gap: 1.5rem;
        justify-content: center;
        font-size: 0.875rem;
    }

    .cobros-qr__meta dt {
        color: #6b7280;
    }

    .cobros-qr__meta dd {
        margin: 0;
        font-weight: 500;
    }

    .cobros-qr__actions {
        display: flex;
        flex-wrap: wrap;
        gap: 0.5rem;
        justify-content: center;
    }

    .cobros-qr__payload {
        width: 100%;
        text-align: left;
        font-size: 0.75rem;
        color: #6b7280;
    }

    .cobros-qr__payload code {
        display: block;
        overflow-wrap: anywhere;
        margin-top: 0.25rem;
    }
</style>

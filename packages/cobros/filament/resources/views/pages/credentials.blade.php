{{--
    Credenciales por sede, banco y ambiente.

    Los campos secretos se pintan siempre vacíos y su valor guardado nunca llega
    al HTML ni al estado de Livewire (solo se indica «Guardado »).
--}}
<x-filament-panels::page>
    <form wire:submit="save" class="cobros-credentials">
        {{ $this->form }}

        <x-filament::section
            :heading="__('cobros-filament::credentials.sections.credential')"
            :description="__('cobros-filament::credentials.subtitle')"
        >
            <div class="cobros-credentials__grid">
                @foreach ($schema as $key => $definition)
                    @php
                        $isSecret = (bool) ($definition['secret'] ?? false);
                        $hasValue = in_array($key, $filledKeys, true);
                    @endphp

                    <label class="cobros-credentials__field" for="cred-{{ $key }}">
                        <span class="cobros-credentials__label">
                            {{ $definition['label'] }}
                            @if ($definition['required'] ?? false)
                                <span class="cobros-credentials__required" aria-hidden="true">*</span>
                            @endif
                        </span>

                        @if ($isSecret)
                            <input
                                id="cred-{{ $key }}"
                                type="password"
                                autocomplete="new-password"
                                class="cobros-credentials__input"
                                wire:model="secrets.{{ $key }}"
                                placeholder="{{ $hasValue ? __('cobros-filament::credentials.secrets.stored') : '••••••••' }}"
                            >
                            <span class="cobros-credentials__hint">
                                {{ $definition['hint'] ?? '' }}
                                {{ $hasValue ? __('cobros-filament::credentials.secrets.leave_blank') : __('cobros-filament::credentials.secrets.not_stored') }}
                            </span>
                        @else
                            <input
                                id="cred-{{ $key }}"
                                type="text"
                                class="cobros-credentials__input"
                                wire:model="values.{{ $key }}"
                            >
                            @isset($definition['hint'])
                                <span class="cobros-credentials__hint">{{ $definition['hint'] }}</span>
                            @endisset
                        @endif
                    </label>
                @endforeach
            </div>
        </x-filament::section>

        <x-filament::section :heading="__('cobros-filament::credentials.sections.current')">
            <dl class="cobros-credentials__meta">
                <div>
                    <dt>{{ __('cobros-filament::credentials.fields.fingerprint') }}</dt>
                    <dd><code>{{ $fingerprint }}</code></dd>
                </div>
                <div>
                    <dt>{{ __('cobros-filament::credentials.fields.account') }}</dt>
                    <dd>{{ $accountMask ?? '—' }}</dd>
                </div>
                <div>
                    <dt>{{ __('cobros-filament::credentials.fields.rotated_at') }}</dt>
                    <dd>{{ $rotatedAt ?? '—' }}</dd>
                </div>
                <div>
                    <dt>{{ __('cobros-filament::credentials.fields.updated_by') }}</dt>
                    <dd>{{ $updatedBy ?? '—' }}</dd>
                </div>
            </dl>

            @if ($lastAudit)
                <p class="cobros-credentials__audit">
                    {{ __('cobros-filament::credentials.audit.'.($lastAudit['action'] ?? 'rotated')) }}
                    · {{ $lastAudit['actor'] ?? __('cobros-filament::credentials.audit.system') }}
                    @if ($lastAudit['at'])
                        · {{ \Illuminate\Support\Carbon::parse($lastAudit['at'])->format('d/m/Y H:i') }}
                    @endif
                </p>
            @endif
        </x-filament::section>

        @if ($testMessage !== null)
            <x-filament::callout
                :color="$testOk ? 'success' : 'danger'"
                :icon="$testOk ? 'heroicon-o-check-circle' : 'heroicon-o-exclamation-triangle'"
                :heading="$testOk ? __('cobros-filament::credentials.messages.test_ok') : __('cobros-filament::credentials.messages.test_failed')"
                :description="$testMessage"
            />
        @endif

        <div class="cobros-credentials__actions">
            @if ($canUpdate)
                <x-filament::button type="submit" icon="heroicon-o-check">
                    {{ __('cobros-filament::credentials.actions.save') }}
                </x-filament::button>
            @endif

            @if ($canTest)
                <x-filament::button
                    type="button"
                    color="info"
                    icon="heroicon-o-signal"
                    wire:click="testConnection"
                    wire:loading.attr="disabled"
                    wire:target="testConnection"
                >
                    {{ __('cobros-filament::credentials.actions.test') }}
                </x-filament::button>
            @endif

            @if ($canDelete && $credential !== null)
                <x-filament::button
                    type="button"
                    color="danger"
                    icon="heroicon-o-trash"
                    wire:click="delete"
                    wire:confirm="{{ __('cobros-filament::credentials.confirm_delete') }}"
                    wire:loading.attr="disabled"
                    wire:target="delete"
                >
                    {{ __('cobros-filament::credentials.actions.delete') }}
                </x-filament::button>
            @endif
        </div>
    </form>
</x-filament-panels::page>

<style>
    .cobros-credentials {
        display: flex;
        flex-direction: column;
        gap: 1.25rem;
    }

    .cobros-credentials__grid {
        display: grid;
        grid-template-columns: minmax(0, 1fr);
        gap: 1rem;
    }

    @media (min-width: 768px) {
        .cobros-credentials__grid {
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }
    }

    .cobros-credentials__field {
        display: flex;
        flex-direction: column;
        gap: 0.375rem;
    }

    .cobros-credentials__label {
        font-size: 0.875rem;
        font-weight: 500;
        color: #374151;
    }

    :is(.dark) .cobros-credentials__label {
        color: #e5e7eb;
    }

    .cobros-credentials__required {
        color: #dc2626;
    }

    .cobros-credentials__input {
        width: 100%;
        border-radius: 0.5rem;
        border: 1px solid #d1d5db;
        background: #fff;
        color: #111827;
        padding: 0.5rem 0.75rem;
        font-size: 0.875rem;
    }

    :is(.dark) .cobros-credentials__input {
        border-color: #374151;
        background: #111827;
        color: #f9fafb;
    }

    .cobros-credentials__hint {
        font-size: 0.75rem;
        color: #6b7280;
    }

    .cobros-credentials__meta {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(10rem, 1fr));
        gap: 1rem;
        font-size: 0.875rem;
    }

    .cobros-credentials__meta dt {
        color: #6b7280;
        font-size: 0.75rem;
        text-transform: uppercase;
        letter-spacing: 0.04em;
    }

    .cobros-credentials__meta dd {
        margin: 0;
        font-weight: 500;
    }

    .cobros-credentials__audit {
        margin-top: 0.75rem;
        font-size: 0.8125rem;
        color: #6b7280;
    }

    .cobros-credentials__actions {
        display: flex;
        flex-wrap: wrap;
        gap: 0.5rem;
    }
</style>

<x-filament-panels::page>
    @include('filament.components.bd-table-styles')

    @if ($dclCheck['blocked'])
        <x-filament::callout
            color="success"
            icon="heroicon-o-shield-check"
            heading="{{ __('sigcm.audit.dcl_verified_badge') }}"
            description="{{ __('sigcm.audit.dcl_verified_description', ['usuario' => $asistenteUser, 'sqlstate' => $dclCheck['sqlstate']]) }}"
        />
    @else
        <x-filament::callout
            color="danger"
            icon="heroicon-o-exclamation-triangle"
            heading="{{ __('sigcm.audit.dcl_alert_badge') }}"
            description="{{ $dclCheck['message'] }}"
        />
    @endif

    <x-filament::section
        heading="{{ __('sigcm.audit.register_heading') }}"
        description="{{ __('sigcm.audit.register_description') }}"
    >
        <div class="sigcm-sql-wrap">
            <table class="sigcm-sql-table">
                <thead>
                    <tr>
                        <th>{{ __('sigcm.fields.id') }}</th>
                        <th>{{ __('sigcm.fields.operation') }}</th>
                        <th>{{ __('sigcm.fields.entity') }}</th>
                        <th>{{ __('sigcm.fields.entity_id') }}</th>
                        <th>{{ __('sigcm.fields.actor') }}</th>
                        <th>{{ __('sigcm.fields.summary') }}</th>
                        <th>{{ __('sigcm.fields.date_time') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($eventos as $evento)
                        @php
                            $opColor = match ($evento->operation) {
                                'SIGN' => 'success',
                                'INSERT' => 'info',
                                'UPDATE' => 'warning',
                                'AMEND' => 'primary',
                                'DELETE' => 'danger',
                                default => 'gray',
                            };
                        @endphp
                        <tr>
                            <td><strong>#{{ $evento->id }}</strong></td>
                            <td>
                                <x-filament::badge color="{{ $opColor }}">
                                    {{ $evento->operation }}
                                </x-filament::badge>
                            </td>
                            <td><span class="sigcm-code">{{ $evento->entity_label }}</span></td>
                            <td>#{{ $evento->entity_id }}</td>
                            <td><span class="sigcm-code">{{ $evento->actor_email }}</span></td>
                            <td>
                                @php($resumen = \App\Support\Audit\AuditSummary::lines($evento->changed_fields_json))
                                @if ($resumen === [])
                                    <span class="sigcm-code">—</span>
                                @else
                                    <span class="sigcm-code">
                                        @foreach ($resumen as $linea)
                                            {{ $linea }}@if (! $loop->last)<br>@endif
                                        @endforeach
                                    </span>
                                @endif
                            </td>
                            <td>{{ \Illuminate\Support\Carbon::parse($evento->occurred_at)->format('d/m/Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" style="text-align: center;">{{ __('sigcm.audit.empty_events') }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-filament::section>
</x-filament-panels::page>

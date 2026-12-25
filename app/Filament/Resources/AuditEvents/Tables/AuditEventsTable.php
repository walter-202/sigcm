<?php

namespace App\Filament\Resources\AuditEvents\Tables;

use App\Filament\Exports\AuditEventExporter;
use App\Filament\Pages\BitacoraAuditoriaPage;
use App\Models\AuditEvent;
use App\Models\User;
use App\Support\Audit\AuditSummary;
use Filament\Actions\Action;
use Filament\Actions\ExportAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Lang;

class AuditEventsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')
                    ->label(__('sigcm.fields.id'))
                    ->formatStateUsing(fn ($state): string => "#{$state}")
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('operation')
                    ->label(__('sigcm.fields.operation'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => Lang::has("sigcm.audit.operations.{$state}")
                        ? (string) __("sigcm.audit.operations.{$state}")
                        : $state)
                    ->color(fn (string $state): string => match ($state) {
                        'SIGN' => 'success',
                        'INSERT' => 'info',
                        'UPDATE' => 'warning',
                        'AMEND' => 'primary',
                        'DELETE' => 'danger',
                        default => 'gray',
                    })
                    ->sortable(),
                TextColumn::make('entity_name')
                    ->label(__('sigcm.fields.entity'))
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (AuditEvent $record): string => $record->entity_label)
                    ->searchable()
                    ->sortable(),
                TextColumn::make('entity_id')
                    ->label(__('sigcm.fields.entity_id'))
                    ->formatStateUsing(fn ($state): string => "#{$state}")
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('actor.email')
                    ->label(__('sigcm.fields.actor'))
                    ->placeholder(__('sigcm.ui.audit.system_actor'))
                    ->limit(16)
                    ->tooltip(fn (AuditEvent $record): ?string => $record->actor?->email)
                    ->searchable(),
                TextColumn::make('changed_fields')
                    ->label(__('sigcm.fields.summary'))
                    // `state()` entrega un único string: con `formatStateUsing` el
                    // arreglo del cast se recorre y se ve el JSON crudo en la celda.
                    ->state(fn (AuditEvent $record): string => AuditSummary::inline($record->changed_fields))
                    ->wrap()
                    ->limit(34)
                    // La celda queda acotada; el tooltip muestra el resumen completo.
                    ->tooltip(fn (AuditEvent $record): string => AuditSummary::inline($record->changed_fields, ' · ') ?: '—')
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->whereRaw('changed_fields::text ILIKE ?', ["%{$search}%"]);
                    }),
                TextColumn::make('occurred_at')
                    ->label(__('sigcm.fields.date_time'))
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('entity_name')
                    ->label(__('sigcm.fields.entity'))
                    ->options(fn (): array => collect(__('sigcm.audit.entities'))
                        ->map(fn (string $label, string $table): string => "{$label} ({$table})")
                        ->all()),
                SelectFilter::make('operation')
                    ->label(__('sigcm.fields.operation'))
                    ->options([
                        'INSERT' => 'INSERT',
                        'UPDATE' => 'UPDATE',
                        'SIGN' => 'SIGN',
                        'AMEND' => 'AMEND',
                        'DELETE' => 'DELETE',
                        'EXPORT' => 'EXPORT',
                        'READ' => 'READ',
                    ]),
                SelectFilter::make('actor_user_id')
                    ->label(__('sigcm.fields.actor'))
                    ->options(fn (): array => User::query()->orderBy('name')->pluck('email', 'id')->all()),
                Filter::make('occurred_at')
                    ->label(__('sigcm.fields.date_range'))
                    ->schema([
                        DatePicker::make('desde')->label(__('sigcm.fields.from_date')),
                        DatePicker::make('hasta')->label(__('sigcm.fields.until_date')),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['desde'] ?? null, fn (Builder $sub, string $date): Builder => $sub->whereDate('occurred_at', '>=', $date))
                            ->when($data['hasta'] ?? null, fn (Builder $sub, string $date): Builder => $sub->whereDate('occurred_at', '<=', $date));
                    }),
            ])
            ->headerActions([
                Action::make('diagnosticoSeguridad')
                    ->label(__('sigcm.actions.dcl_diagnostics'))
                    ->icon(Heroicon::OutlinedShieldCheck)
                    ->color('gray')
                    ->url(fn (): string => BitacoraAuditoriaPage::getUrl()),
                ExportAction::make('exportarAuditoria')
                    ->label(__('exportaciones.actions.export_audit_events'))
                    ->exporter(AuditEventExporter::class)
                    ->visible(fn (): bool => auth()->user()?->can('export', AuditEvent::class) ?? false)
                    ->authorize(fn (): bool => auth()->user()?->can('export', AuditEvent::class) ?? false),
            ])
            ->recordActions([
                ViewAction::make()
                    ->iconButton()
                    ->tooltip(__('sigcm.actions.view_detail')),
            ]);
    }
}

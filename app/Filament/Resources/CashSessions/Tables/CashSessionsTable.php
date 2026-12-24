<?php

declare(strict_types=1);

namespace App\Filament\Resources\CashSessions\Tables;

use App\Filament\Exports\CashSessionExporter;
use App\Filament\Pages\RecepcionHoy;
use App\Filament\Resources\Charges\ChargeResource;
use App\Models\CashSession;
use App\Models\Charge;
use Filament\Actions\Action;
use Filament\Actions\ExportAction;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Walter\Cobros\Money;

class CashSessionsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->stackedOnMobile()
            ->columns([
                TextColumn::make('id')->label(__('caja.fields.id'))->sortable(),
                TextColumn::make('user.name')->label(__('caja.fields.user'))->searchable(),
                TextColumn::make('site.name')->label(__('caja.fields.site'))->searchable(),
                TextColumn::make('status')
                    ->label(__('caja.fields.status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __('caja.session_states.'.$state))
                    ->color(fn (string $state): string => $state === CashSession::STATUS_OPEN ? 'success' : 'gray'),
                TextColumn::make('opened_at')->label(__('caja.fields.opened_at'))->dateTime()->sortable(),
                TextColumn::make('closed_at')->label(__('caja.fields.closed_at'))->dateTime()->placeholder('—'),
                TextColumn::make('difference_cents')
                    ->label(__('caja.fields.difference'))
                    ->state(fn (CashSession $record): string => $record->difference_cents === null
                        ? '—'
                        : Money::formatCents((int) $record->difference_cents))
                    ->badge()
                    ->color(fn (CashSession $record): string => (int) ($record->difference_cents ?? 0) === 0 ? 'gray' : 'danger'),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                Filter::make('del_dia')
                    ->label(__('caja.filters.today'))
                    ->query(fn (Builder $query): Builder => $query->whereDate('opened_at', Carbon::today())),
            ])
            ->headerActions([
                ExportAction::make('exportarCaja')
                    ->label(__('caja.actions.export_report'))
                    ->exporter(CashSessionExporter::class)
                    ->visible(fn (): bool => auth()->user()?->can('ViewAny:CobrosReport') ?? false)
                    ->authorize(fn (): bool => auth()->user()?->can('ViewAny:CobrosReport') ?? false),
            ])
            ->recordActions([
                ViewAction::make(),
            ])
            ->emptyStateHeading(__('caja.empty_heading'))
            ->emptyStateDescription(__('caja.empty_description'))
            ->emptyStateActions([
                Action::make('irCobrosDesdeCaja')
                    ->label(__('caja.charges.nav'))
                    ->icon(Heroicon::OutlinedBanknotes)
                    ->color('gray')
                    ->visible(fn (): bool => Auth::user()?->can('viewAny', Charge::class) ?? false)
                    ->url(fn (): string => ChargeResource::getUrl('index')),
                Action::make('irRecepcionDesdeCaja')
                    ->label(__('caja.charges.go_reception_today'))
                    ->icon(Heroicon::OutlinedQueueList)
                    ->color('gray')
                    ->visible(fn (): bool => RecepcionHoy::canAccess())
                    ->url(fn (): string => RecepcionHoy::getUrl()),
            ]);
    }
}

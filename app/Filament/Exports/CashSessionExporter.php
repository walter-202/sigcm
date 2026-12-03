<?php

declare(strict_types=1);

namespace App\Filament\Exports;

use App\Models\CashSession;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Support\Number;
use Walter\Cobros\Money;

/**
 * Reporte diario de cajas por sede y método (#40).
 *
 * Exporta el total por método congelado al cierre; las cajas abiertas muestran
 * sus totales actuales.
 */
class CashSessionExporter extends Exporter
{
    protected static ?string $model = CashSession::class;

    /**
     * @return array<int, ExportColumn>
     */
    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')->label(__('caja.fields.id')),
            ExportColumn::make('site.name')->label(__('caja.fields.site')),
            ExportColumn::make('user.name')->label(__('caja.fields.user')),
            ExportColumn::make('status')
                ->label(__('caja.fields.status'))
                ->formatStateUsing(fn (string $state): string => __('caja.session_states.'.$state)),
            ExportColumn::make('opened_at')
                ->label(__('caja.fields.opened_at'))
                ->formatStateUsing(fn ($state): string => $state
                    ? $state->timezone((string) config('app.timezone', 'America/La_Paz'))->format('d/m/Y H:i')
                    : '-'),
            ExportColumn::make('closed_at')
                ->label(__('caja.fields.closed_at'))
                ->formatStateUsing(fn ($state): string => $state
                    ? $state->timezone((string) config('app.timezone', 'America/La_Paz'))->format('d/m/Y H:i')
                    : '-'),
            ExportColumn::make('opening_cents')
                ->label(__('caja.fields.opening_amount'))
                ->formatStateUsing(fn ($state): string => Money::formatCents((int) $state)),
            ExportColumn::make('cash_total')
                ->label(__('caja.fields.cash_total'))
                ->state(fn (CashSession $record): string => Money::formatCents((int) ($record->totals()['cash'] ?? 0))),
            ExportColumn::make('transfer_total')
                ->label(__('caja.methods.transfer'))
                ->state(fn (CashSession $record): string => Money::formatCents((int) ($record->totals()['transfer'] ?? 0))),
            ExportColumn::make('card_total')
                ->label(__('caja.methods.card'))
                ->state(fn (CashSession $record): string => Money::formatCents((int) ($record->totals()['card'] ?? 0))),
            ExportColumn::make('voucher_total')
                ->label(__('caja.methods.voucher'))
                ->state(fn (CashSession $record): string => Money::formatCents((int) ($record->totals()['other'] ?? 0))),
            ExportColumn::make('expected_cash_cents')
                ->label(__('caja.fields.expected'))
                ->formatStateUsing(fn ($state): string => $state === null ? '-' : Money::formatCents((int) $state)),
            ExportColumn::make('counted_cash_cents')
                ->label(__('caja.fields.counted_amount'))
                ->formatStateUsing(fn ($state): string => $state === null ? '-' : Money::formatCents((int) $state)),
            ExportColumn::make('difference_cents')
                ->label(__('caja.fields.difference'))
                ->formatStateUsing(fn ($state): string => $state === null ? '-' : Money::formatCents((int) $state)),
            ExportColumn::make('closing_notes')->label(__('caja.fields.notes')),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        return __('exportaciones.notifications.export_completed_body', [
            'count' => Number::format($export->successful_rows),
        ]);
    }
}

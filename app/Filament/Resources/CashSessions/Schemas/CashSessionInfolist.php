<?php

declare(strict_types=1);

namespace App\Filament\Resources\CashSessions\Schemas;

use App\Models\CashSession;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Money;

/**
 * Detalle de la caja con el resumen de cierre (#40, FIN-04).
 *
 * Muestra los totales por método y —si está cerrada— el esperado, el contado y
 * la diferencia con observaciones.
 */
class CashSessionInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('caja.title'))
                    ->columns(3)
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('user.name')->label(__('caja.fields.user')),
                        TextEntry::make('site.name')->label(__('caja.fields.site')),
                        TextEntry::make('status')
                            ->label(__('caja.fields.status'))
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => __('caja.session_states.'.$state)),
                        TextEntry::make('opened_at')->label(__('caja.fields.opened_at'))->dateTime(),
                        TextEntry::make('closed_at')->label(__('caja.fields.closed_at'))->dateTime()->placeholder('—'),
                        TextEntry::make('opening_cents')
                            ->label(__('caja.fields.opening_amount'))
                            ->state(fn (CashSession $record): string => Money::formatCents($record->opening_cents)),
                    ]),
                Section::make(__('caja.section_totals'))
                    ->columns(3)
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('total_cash')
                            ->label(__('caja.fields.cash_total'))
                            ->state(fn (CashSession $record): string => Money::formatCents((int) ($record->totals()['cash'] ?? 0))),
                        TextEntry::make('total_transfer')
                            ->label(__('caja.fields.transfer_total'))
                            ->state(fn (CashSession $record): string => Money::formatCents((int) ($record->totals()['transfer'] ?? 0))),
                        TextEntry::make('total_card')
                            ->label(__('caja.methods.card'))
                            ->state(fn (CashSession $record): string => Money::formatCents((int) ($record->totals()['card'] ?? 0))),
                        TextEntry::make('total_voucher')
                            ->label(__('caja.methods.voucher'))
                            ->state(fn (CashSession $record): string => Money::formatCents((int) ($record->totals()['other'] ?? 0))),
                        TextEntry::make('expected_cash_cents')
                            ->label(__('caja.fields.expected'))
                            ->state(fn (CashSession $record): string => $record->expected_cash_cents === null
                                ? '—'
                                : Money::formatCents($record->expected_cash_cents)),
                        TextEntry::make('counted_cash_cents')
                            ->label(__('caja.fields.counted_amount'))
                            ->state(fn (CashSession $record): string => $record->counted_cash_cents === null
                                ? '—'
                                : Money::formatCents($record->counted_cash_cents)),
                        TextEntry::make('difference_cents')
                            ->label(__('caja.fields.difference'))
                            ->badge()
                            ->state(fn (CashSession $record): string => $record->difference_cents === null
                                ? '—'
                                : Money::formatCents($record->difference_cents))
                            ->color(fn (CashSession $record): string => (int) ($record->difference_cents ?? 0) === 0 ? 'gray' : 'danger'),
                        TextEntry::make('closing_notes')
                            ->label(__('caja.fields.notes'))
                            ->placeholder('—')
                            ->columnSpanFull(),
                    ]),
                Section::make(__('caja.section_payments'))
                    ->heading(__('caja.section_payments'))
                    ->columnSpanFull()
                    ->schema([
                        RepeatableEntry::make('payments')
                            ->label(__('caja.section_payments'))
                            ->hiddenLabel()
                            ->columns(5)
                            ->schema([
                                TextEntry::make('id')
                                    ->label(__('caja.fields.id'))
                                    ->formatStateUsing(fn (mixed $state): string => '#'.$state),
                                TextEntry::make('receipt')
                                    ->label(__('caja.actions.print_receipt'))
                                    ->state(fn (mixed $record): string => $record->status === PaymentStatus::Rejected
                                        ? __('caja.receipt.not_printable')
                                        : __('caja.actions.print_receipt'))
                                    ->color(fn (mixed $record): string => $record->status === PaymentStatus::Rejected ? 'gray' : 'primary')
                                    ->url(fn (mixed $record): ?string => $record->status === PaymentStatus::Rejected
                                        ? null
                                        : route('sigcm.cobros.payment_receipt', ['payment' => $record->getKey()])),
                                TextEntry::make('method')
                                    ->label(__('caja.fields.method'))
                                    ->formatStateUsing(fn (mixed $state): string => __('caja.methods.'.($state instanceof \BackedEnum ? $state->value : (string) $state))),
                                TextEntry::make('amount')
                                    ->label(__('caja.fields.amount'))
                                    ->state(fn ($record): string => $record->amount?->format() ?? '—'),
                                TextEntry::make('status')
                                    ->label(__('caja.fields.status'))
                                    ->badge()
                                    ->formatStateUsing(fn (mixed $state): string => $state instanceof PaymentStatus
                                        ? $state->label()
                                        : __('caja.payment_status.'.(string) $state)),
                            ]),
                    ]),
            ]);
    }
}

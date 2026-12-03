<?php

declare(strict_types=1);

namespace App\Filament\Resources\Charges\Schemas;

use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Money;

class ChargeInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('caja.charges.section'))
                    ->columns(3)
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('public_id')->label(__('caja.charges.fields.code')),
                        TextEntry::make('concept')->label(__('caja.charges.fields.concept')),
                        TextEntry::make('status')->label(__('caja.charges.fields.status'))->badge(),
                        TextEntry::make('amount')
                            ->label(__('caja.charges.fields.amount'))
                            ->state(fn (Charge $record): string => $record->amount->format()),
                        TextEntry::make('paid_amount')
                            ->label(__('caja.charges.fields.paid'))
                            ->state(fn (Charge $record): string => Money::formatCents(
                                (int) $record->getAttribute('paid_amount_cents') ?: 0,
                            )),
                        TextEntry::make('reference')->label(__('caja.charges.fields.reference')),
                    ]),
            ]);
    }
}

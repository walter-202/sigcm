<?php

declare(strict_types=1);

namespace App\Filament\Resources\Services\Tables;

use App\Models\Service;
use App\Support\Sites\CurrentSite;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;

class ServicesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('servicios.fields.name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('specialty')
                    ->label(__('servicios.fields.specialty'))
                    ->searchable()
                    ->placeholder('-'),
                TextColumn::make('duration_minutes')
                    ->label(__('servicios.fields.duration_minutes'))
                    ->numeric()
                    ->suffix(' min')
                    ->sortable(),
                TextColumn::make('current_price')
                    ->label(__('servicios.fields.current_price'))
                    ->state(function (Service $record): string {
                        $price = $record->priceFor(
                            app(CurrentSite::class)->resolveId(),
                            Carbon::today(),
                        );

                        return $price?->formatted() ?? '—';
                    })
                    ->badge()
                    ->color('success'),
                IconColumn::make('is_active')
                    ->label(__('servicios.fields.is_active'))
                    ->boolean(),
            ])
            ->emptyStateHeading(__('servicios.empty.heading'))
            ->emptyStateDescription(__('servicios.empty.description'))
            ->defaultSort('name')
            ->filters([
                TernaryFilter::make('is_active')
                    ->label(__('servicios.fields.is_active')),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }
}

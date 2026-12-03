<?php

declare(strict_types=1);

namespace App\Filament\Resources\Sites\Tables;

use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class SitesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('sedes.fields.name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('code')
                    ->label(__('sedes.fields.code'))
                    ->badge()
                    ->searchable(),
                TextColumn::make('address')
                    ->label(__('sedes.fields.address'))
                    ->placeholder('-')
                    ->limit(40),
                TextColumn::make('phone')
                    ->label(__('sedes.fields.phone'))
                    ->placeholder('-'),
                TextColumn::make('doctors_count')
                    ->label(__('sedes.fields.doctors'))
                    ->counts('doctors')
                    ->badge()
                    ->color('gray'),
                TextColumn::make('appointments_count')
                    ->label(__('sedes.nav'))
                    ->counts('appointments')
                    ->badge()
                    ->color('primary'),
                IconColumn::make('is_active')
                    ->label(__('sedes.fields.is_active'))
                    ->boolean(),
            ])
            ->defaultSort('name')
            ->recordActions([
                EditAction::make(),
            ]);
    }
}

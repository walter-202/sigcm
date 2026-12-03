<?php

declare(strict_types=1);

namespace App\Filament\Resources\Services\RelationManagers;

use App\Models\ServicePrice;
use App\Models\Site;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Precios del servicio por sede y vigencia (#37).
 *
 * Un precio con cobros asociados no se edita: se cierra su vigencia y se crea
 * uno nuevo. La restricción EXCLUDE de la base impide solapamientos.
 */
class PricesRelationManager extends RelationManager
{
    protected static string $relationship = 'prices';

    protected static ?string $title = null;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('servicios.section_prices');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('site_id')
                    ->label(__('servicios.fields.site'))
                    ->options(fn (): array => Site::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->placeholder(__('servicios.prices.all_sites'))
                    ->nullable(),
                TextInput::make('price')
                    ->label(__('servicios.fields.price'))
                    ->numeric()
                    ->prefix('Bs')
                    ->step('0.01')
                    ->required(),
                DatePicker::make('valid_from')
                    ->label(__('servicios.fields.valid_from'))
                    ->default(fn (): Carbon => Carbon::today())
                    ->required(),
                DatePicker::make('valid_to')
                    ->label(__('servicios.fields.valid_to'))
                    ->placeholder(__('servicios.prices.open_ended'))
                    ->afterOrEqual('valid_from'),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('site.name')
                    ->label(__('servicios.fields.site'))
                    ->placeholder(__('servicios.prices.all_sites')),
                TextColumn::make('price')
                    ->label(__('servicios.fields.price'))
                    ->formatStateUsing(fn (ServicePrice $record): string => $record->formatted())
                    ->badge()
                    ->color('success'),
                TextColumn::make('valid_from')
                    ->label(__('servicios.fields.valid_from'))
                    ->date()
                    ->sortable(),
                TextColumn::make('valid_to')
                    ->label(__('servicios.fields.valid_to'))
                    ->date()
                    ->placeholder(__('servicios.prices.open_ended')),
            ])
            ->defaultSort('valid_from', 'desc')
            ->headerActions([
                CreateAction::make()
                    ->label(__('servicios.prices.add'))
                    ->mutateDataUsing(function (array $data): array {
                        $data['currency'] = 'BOB';

                        return $data;
                    }),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }
}

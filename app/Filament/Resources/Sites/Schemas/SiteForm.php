<?php

declare(strict_types=1);

namespace App\Filament\Resources\Sites\Schemas;

use App\Models\Doctor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class SiteForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('sedes.section'))
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('name')
                            ->label(__('sedes.fields.name'))
                            ->required()
                            ->maxLength(120),
                        TextInput::make('code')
                            ->label(__('sedes.fields.code'))
                            ->required()
                            ->unique(ignoreRecord: true)
                            ->maxLength(20),
                        TextInput::make('address')
                            ->label(__('sedes.fields.address'))
                            ->maxLength(200)
                            ->columnSpanFull(),
                        TextInput::make('phone')
                            ->label(__('sedes.fields.phone'))
                            ->tel()
                            ->maxLength(30),
                        TextInput::make('timezone')
                            ->label(__('sedes.fields.timezone'))
                            ->default('America/La_Paz')
                            ->required()
                            ->maxLength(64),
                        Toggle::make('is_active')
                            ->label(__('sedes.fields.is_active'))
                            ->default(true),
                        Select::make('users')
                            ->label(__('sedes.fields.users'))
                            ->relationship('users', 'name')
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->columnSpanFull(),
                        Select::make('doctors')
                            ->label(__('sedes.fields.doctors'))
                            ->relationship('doctors', 'last_names')
                            ->getOptionLabelFromRecordUsing(
                                fn (Doctor $record): string => $record->fullNameLabel()
                            )
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}

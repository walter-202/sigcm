<?php

declare(strict_types=1);

namespace App\Filament\Resources\Services\Schemas;

use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ServiceForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('servicios.section'))
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('name')
                            ->label(__('servicios.fields.name'))
                            ->required()
                            ->maxLength(150),
                        TextInput::make('specialty')
                            ->label(__('servicios.fields.specialty'))
                            ->maxLength(120),
                        TextInput::make('duration_minutes')
                            ->label(__('servicios.fields.duration_minutes'))
                            ->numeric()
                            ->integer()
                            ->minValue(5)
                            ->maxValue(240)
                            ->default(30)
                            ->required(),
                        Toggle::make('is_active')
                            ->label(__('servicios.fields.is_active'))
                            ->default(true),
                        Textarea::make('description')
                            ->label(__('servicios.fields.description'))
                            ->maxLength(255)
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}

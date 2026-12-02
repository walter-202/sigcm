<?php

declare(strict_types=1);

arch('el dominio es PHP puro')
    ->expect('App\Domain')
    ->not->toUse(['Illuminate', 'Filament', 'Livewire', 'App\Models', 'App\Filament', 'App\Infrastructure']);

arch('el dominio usa strict_types')->expect('App\Domain')->toUseStrictTypes();

arch('los enums de la aplicación son enums')->expect('App\Enums')->toBeEnums();

arch('sin funciones de depuración olvidadas')
    ->expect(['dd', 'dump', 'ray', 'var_dump'])->not->toBeUsed();

arch('los modelos no conocen a Filament')
    ->expect('App\Models')->not->toUse(['App\Filament', 'Filament\Forms', 'Filament\Tables']);

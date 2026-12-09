<?php

declare(strict_types=1);

/**
 * Regla de capa de aplicación (#54, PR 1).
 *
 * Las Actions de dominio no conocen Filament ni Livewire: devuelven modelos o
 * lanzan excepciones de dominio, y la pantalla se encarga de notificar.
 *
 * La regla global (`App\Filament` no usa `DB` ni `App\Services`) impide regresar a
 * servicios monolíticos en la capa de interfaz.
 */
arch('las Actions no conocen Filament ni Livewire')
    ->expect('App\Actions')
    ->not->toUse([
        'Filament',
        'Livewire',
    ]);

arch('las Actions de citas no usan servicios heredados')
    ->expect('App\Actions\Appointments')
    ->not->toUse([
        'App\Services',
    ]);

arch('los recursos de citas de Filament no usan DB ni servicios heredados')
    ->expect('App\Filament\Resources\Appointments')
    ->not->toUse([
        'Illuminate\Support\Facades\DB',
        'App\Services',
    ]);

arch('las Actions usan strict_types y son finales')
    ->expect('App\Actions')
    ->toUseStrictTypes()
    ->toBeFinal();

arch('el traductor de errores no depende de Filament')
    ->expect('App\Support\Database')
    ->not->toUse(['Filament']);

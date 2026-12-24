<?php

declare(strict_types=1);

arch('el paquete no depende de la app ni de sigcm')
    ->expect('BookingSlots\Filament')
    ->not->toUse(['App', 'Sigcm', 'Guava'])
    ->ignoring('BookingSlots\Filament\Tests');

arch('el paquete declara tipos estrictos')
    ->expect('BookingSlots\Filament')
    ->toUseStrictTypes()
    ->ignoring('BookingSlots\Filament\Tests');

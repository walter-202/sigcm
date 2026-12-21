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

arch('las pantallas de Filament no usan DB ni servicios monolíticos')
    ->expect('App\Filament')
    ->not->toUse(['Illuminate\Support\Facades\DB', 'App\Services']);

arch('las actions de aplicación usan strict_types, son final y no dependen de la capa UI')
    ->expect('App\Actions')
    ->toUseStrictTypes()
    ->toBeFinal()
    ->not->toUse(['App\Filament', 'Filament', 'Livewire']);

arch('las queries de lectura usan strict_types, son final y no dependen de la capa UI')
    ->expect('App\Queries')
    ->toUseStrictTypes()
    ->toBeFinal()
    ->not->toUse(['App\Filament', 'Filament', 'Livewire']);

arch('los DTOs de aplicación son readonly, final, estrictos y agnósticos de HTTP/UI')
    ->expect('App\Data')
    ->toUseStrictTypes()
    ->toBeFinal()
    ->toBeReadonly()
    ->not->toUse(['App\Filament', 'Filament', 'Livewire', 'Illuminate\Http']);

arch('el núcleo de cobros no depende de la app ni de Filament')
    ->expect([
        'Walter\Cobros\Contracts',
        'Walter\Cobros\Data',
        'Walter\Cobros\Enums',
        'Walter\Cobros\Events',
        'Walter\Cobros\Exceptions',
        'Walter\Cobros\Models',
        'Walter\Cobros\Support',
    ])
    ->not->toUse(['App', 'Filament']);

arch('el driver Baneco de cobros no depende de la app ni de Filament')
    ->expect('Walter\Cobros\Baneco')
    ->not->toUse(['App', 'Filament']);

arch('el plugin Filament de cobros no depende de la app consumidora')
    ->expect('Walter\Cobros\Filament')
    ->not->toUse(['App']);

arch('enums, policies y middleware usan strict_types')
    ->expect(['App\Enums', 'App\Policies', 'App\Http\Middleware'])
    ->toUseStrictTypes();

test('las pantallas de Filament no consultan roles directamente (usar Policies/Shield)', function (): void {
    $directory = dirname(__DIR__, 2).'/app/Filament';
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));
    $violations = [];

    foreach ($iterator as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $contents = (string) file_get_contents($file->getPathname());

        if (preg_match('/->has(?:Any)?Role\s*\(/', $contents) === 1) {
            $violations[] = str_replace(dirname(__DIR__, 2).'/', '', str_replace('\\', '/', $file->getPathname()));
        }
    }

    expect($violations)->toBe([]);
});

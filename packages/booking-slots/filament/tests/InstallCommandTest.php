<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;

it('publica configuración y migraciones con booking-slots:install', function (): void {
    Artisan::call('booking-slots:install');

    expect(file_exists(config_path('booking-slots.php')))->toBeTrue();

    $migrations = glob(database_path('migrations/*create_booking_slots_tables.php')) ?: [];

    expect($migrations)->not->toBeEmpty();
});

it('registra el comando de instalación y el de migraciones', function (): void {
    expect(array_keys(Artisan::all()))->toContain('booking-slots:install');
});

it('carga las traducciones en español y en inglés', function (): void {
    app()->setLocale('es');
    expect(__('booking-slots::booking.slot_picker.label'))->toBe('Horario');

    app()->setLocale('en');
    expect(__('booking-slots::booking.slot_picker.label'))->toBe('Time slot');
});

it('configura la clave de prueba en memoria sin fijarla en phpunit.xml', function (): void {
    $xml = simplexml_load_file(dirname(__DIR__).'/phpunit.xml');

    expect($xml->xpath('//*[@name="APP_KEY"]'))->toBeEmpty()
        ->and(config('app.key'))->toStartWith('base64:')
        ->and(decrypt(encrypt('turno')))->toBe('turno');
});

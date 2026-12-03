<?php

use Spatie\LaravelData\Data;
use Spatie\LaravelSettings\SettingsCasts\DataCast;
use Spatie\LaravelSettings\SettingsCasts\DateTimeInterfaceCast;
use Spatie\LaravelSettings\SettingsCasts\DateTimeZoneCast;
use Spatie\LaravelSettings\SettingsRepositories\DatabaseSettingsRepository;
use Spatie\LaravelSettings\SettingsRepositories\RedisSettingsRepository;

return [

    /*
    |--------------------------------------------------------------------------
    | Settings
    |--------------------------------------------------------------------------
    |
    | Cada clase de `app/Settings` se registra aquí; las de este proyecto se
    | descubren automáticamente desde `auto_discover_settings`.
    |
    */

    'settings' => [],

    'setting_class_path' => app_path('Settings'),

    /*
    | Las migraciones de ajustes (crear, renombrar o borrar propiedades) viven en
    | `database/settings` y las corre `php artisan migrate`.
    */
    'migrations_paths' => [
        database_path('settings'),
    ],

    'default_repository' => 'database',

    'repositories' => [
        'database' => [
            'type' => DatabaseSettingsRepository::class,
            'model' => null,
            'table' => 'settings',
            'connection' => null,
        ],
        'redis' => [
            'type' => RedisSettingsRepository::class,
            'connection' => null,
            'prefix' => null,
        ],
    ],

    'encoder' => null,
    'decoder' => null,

    /*
    | Lectura con caché: cada guardado invalida la clave del grupo. En el
    | entorno `testing` se desactiva para que una prueba no vea el valor que
    | dejó otra en el mismo proceso (el store `array` vive todo el proceso).
    */
    'cache' => [
        'enabled' => (bool) env('SETTINGS_CACHE_ENABLED', env('APP_ENV') !== 'testing'),
        'store' => null,
        'prefix' => null,
        'ttl' => null,
        'memo' => false,
    ],

    'global_casts' => [
        DateTimeInterface::class => DateTimeInterfaceCast::class,
        DateTimeZone::class => DateTimeZoneCast::class,
        Data::class => DataCast::class,
    ],

    'auto_discover_settings' => [
        app_path('Settings'),
    ],

    'discovered_settings_cache_path' => base_path('bootstrap/cache'),
];

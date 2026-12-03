<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Activar las pantallas
    |--------------------------------------------------------------------------
    |
    | El plugin se añade al panel indicado sin tocar su proveedor. Se puede
    | apagar en entornos que no deban exponer credenciales ni avisos.
    |
    */

    'enabled' => (bool) env('COBROS_FILAMENT_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Panel de Filament
    |--------------------------------------------------------------------------
    */

    'panel' => env('COBROS_FILAMENT_PANEL', 'admin'),

    /*
    |--------------------------------------------------------------------------
    | Permisos (Shield)
    |--------------------------------------------------------------------------
    |
    | Los nombres siguen la convención de Shield `Acción:Entidad`. Por defecto
    | solo `super_admin` los recibe; el resto de roles no ve credenciales.
    |
    */

    'permissions' => [
        'viewAny' => 'ViewAny:CobrosCredential',
        'update' => 'Update:CobrosCredential',
        'delete' => 'Delete:CobrosCredential',
        'test' => 'Test:CobrosCredential',
        'viewAnyNotice' => 'ViewAny:CobrosNotice',
        'viewNotice' => 'View:CobrosNotice',
    ],

    /*
    |--------------------------------------------------------------------------
    | Cobro con QR
    |--------------------------------------------------------------------------
    |
    | Driver que se ofrece en la acción «Cobrar con QR». El cobro real lo
    | resuelve el núcleo con las credenciales de la sede del cobro.
    |
    */

    'qr_driver' => env('COBROS_QR_DRIVER'),

    'qr_poll_seconds' => (int) env('COBROS_QR_POLL_SECONDS', 3),
];

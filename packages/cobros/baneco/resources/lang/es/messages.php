<?php

declare(strict_types=1);

/*
| Mensajes propios del driver Baneco.
|
| El texto crudo del banco nunca se muestra al usuario: va al log con su
| código, y aquí se traduce a un mensaje accionable.
*/

return [
    'codes' => [
        'invalid_credentials' => 'Baneco rechazó el usuario o la contraseña del comercio.',
        'invalid_branch' => 'El código de sucursal no corresponde a la cuenta de abono.',
        'invalid_amount' => 'El monto del cobro no es válido para Baneco.',
        'duplicate' => 'El banco ya tiene un QR vigente para esta referencia.',
        'unknown' => 'El banco rechazó la operación. Revisa la configuración del comercio o contacta a soporte.',
    ],

    'errors' => [
        'cancel_not_confirmed' => 'El banco no confirmó la anulación del QR; no se generó uno nuevo.',
    ],

    'health' => [
        'authenticated' => 'Autenticación correcta contra el banco.',
        'desa_ok' => 'Autenticación correcta contra el ambiente DESA de Baneco (pruebas).',
        'auth_failed' => 'El banco rechazó el usuario o la contraseña del comercio.',
        'unreachable' => 'No se pudo contactar al banco: revisa la URL y la conectividad.',
        'rejected' => 'El banco respondió con un error de negocio al autenticar. Revisa la configuración del comercio.',
        'failed' => 'No se pudo probar la conexión con el banco.',
    ],

    'webhook' => [
        'unsigned' => 'Aviso sin firma: se consultará el estado del cobro.',
        'secret_missing' => 'El aviso trae firma pero el comercio no tiene secreto configurado; se consultará el estado.',
        'bad_signature' => 'La firma del aviso no coincide: se descarta.',
    ],
];

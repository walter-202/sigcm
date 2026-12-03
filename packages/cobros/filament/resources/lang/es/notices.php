<?php

return [
    'nav' => 'Avisos de pago',
    'title' => 'Avisos de pago recibidos',
    'singular' => 'Aviso de pago',
    'plural' => 'Avisos de pago',
    'detail_title' => 'Aviso de pago #:id',
    'pending' => 'Pendiente',
    'payload_help' => 'El aviso se guarda redactado: no incluye datos del pagador ni credenciales del banco.',

    'sections' => [
        'notice' => 'Datos del aviso',
        'payload' => 'Carga redactada',
    ],

    'fields' => [
        'id' => 'N.º',
        'driver' => 'Banco',
        'site' => 'Sede',
        'verdict' => 'Resultado',
        'external_id' => 'ID en el banco',
        'payment' => 'Pago',
        'attempts' => 'Intentos',
        'processed_at' => 'Procesado el',
        'received_at' => 'Recibido el',
        'error' => 'Error',
        'payload' => 'Carga',
    ],

    'drivers' => [
        'baneco' => 'Baneco',
        'fake' => 'Banco de pruebas',
    ],

    'verdicts' => [
        'signed' => 'Firmado',
        'unsigned_needs_poll' => 'Sin firma (requiere consulta)',
        'invalid' => 'Inválido',
    ],
];

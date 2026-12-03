<?php

return [
    'action' => 'Cobrar con QR',
    'heading' => 'Cobro con QR',
    'amount' => 'Monto a cobrar',
    'status' => 'Estado',
    'expires_at' => 'Vence',
    'image_alt' => 'Código QR de cobro',
    'regenerate' => 'Regenerar',
    'void' => 'Anular QR',
    'close' => 'Cerrar',
    'confirm_void' => '¿Anular este QR? El banco puede tardar en confirmarlo.',
    'payload_toggle' => 'Ver el contenido del QR',

    'driver' => [
        'baneco' => 'Baneco (QR Simple)',
        'fake' => 'Banco de pruebas',
    ],

    'reasons' => [
        'not_payable' => 'El cobro no está pendiente o ya no tiene saldo.',
        'no_site' => 'El cobro no tiene sede asignada.',
        'no_credentials' => 'La sede no tiene credenciales activas de cobro QR.',
        'unsupported_driver' => 'El driver configurado no permite cobrar con QR.',
    ],

    'messages' => [
        'unavailable_title' => 'No se pudo iniciar el cobro',
        'unavailable_body' => 'Revisa las credenciales de la sede y vuelve a intentarlo.',
        'pending_title' => 'Esperando el QR del banco',
        'pending_body' => 'El banco todavía no devolvió la imagen. Esta ventana se actualiza sola.',
        'completed' => 'Pago confirmado',
        'regenerated' => 'Se generó un QR nuevo.',
        'cancelled' => 'QR anulado.',
        'cancel_failed' => 'No se pudo anular el QR.',
        'cancel_unsupported' => 'El driver no permite anular el QR desde la aplicación.',
        'cancel_not_confirmed' => 'El banco no confirmó la anulación: el QR anterior podría seguir vigente. No se generó uno nuevo; revisa el estado antes de reintentar.',
        'reconsult_review' => 'El pago quedó en revisión tras la anulación. Consúltalo antes de generar otro QR.',
    ],
];

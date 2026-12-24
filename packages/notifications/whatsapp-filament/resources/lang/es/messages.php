<?php

declare(strict_types=1);

return [
    'nav' => 'WhatsApp Cloud API',
    'title' => 'Credenciales WhatsApp Cloud API',
    'subtitle' => 'Configure el número emisor, token cifrado y plantilla por sede.',
    'sections' => [
        'context' => 'Sede y conexión',
        'template' => 'Plantilla por defecto',
        'secret' => 'Token de acceso (cifrado)',
    ],
    'fields' => [
        'site_id' => 'Sede',
        'phone_number_id' => 'Phone Number ID (Meta)',
        'graph_base_url' => 'URL base Graph API',
        'graph_version' => 'Versión Graph API',
        'default_template_name' => 'Nombre de plantilla',
        'default_template_language' => 'Idioma de plantilla',
        'token' => 'Token permanente Meta',
        'token_helper' => 'El token nunca se muestra tras guardarse. Déjelo vacío para conservar el actual.',
        'test_phone' => 'Celular destino de prueba',
        'test_body' => 'Texto de prueba',
    ],
    'actions' => [
        'save' => 'Guardar configuración',
        'send_test' => 'Enviar prueba',
    ],
    'messages' => [
        'saved' => 'Credenciales de WhatsApp guardadas correctamente.',
        'token_configured' => 'Token de acceso configurado en bóveda cifrada.',
        'token_missing' => 'Sin token de acceso guardado para esta sede.',
        'test_sent' => 'Mensaje de prueba enviado a :recipient.',
        'test_failed' => 'No se pudo enviar el mensaje de prueba.',
        'incomplete' => 'Complete Phone Number ID y token antes de enviar una prueba.',
    ],
];

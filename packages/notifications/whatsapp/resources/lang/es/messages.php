<?php

declare(strict_types=1);

return [
    'errors' => [
        'missing_message_id' => 'WhatsApp no devolvió un identificador de mensaje.',
        'incomplete_credentials' => 'Las credenciales de WhatsApp Cloud API están incompletas para esta sede.',
        'invalid_recipient' => 'El número de teléfono de destino no es válido para WhatsApp.',
        'empty_body' => 'El mensaje de WhatsApp requiere texto o una plantilla configurada.',
        'connection_error' => 'No se pudo conectar con WhatsApp Cloud API: :message',
        'http_error' => 'WhatsApp Cloud API respondió con HTTP :status.',
    ],
];

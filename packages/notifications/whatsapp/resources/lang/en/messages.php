<?php

declare(strict_types=1);

return [
    'errors' => [
        'missing_message_id' => 'WhatsApp did not return a message ID.',
        'incomplete_credentials' => 'WhatsApp Cloud API credentials are incomplete for this site.',
        'invalid_recipient' => 'The recipient phone number is not valid for WhatsApp.',
        'empty_body' => 'A WhatsApp message requires either body text or a template.',
        'connection_error' => 'Could not connect to WhatsApp Cloud API: :message',
        'http_error' => 'WhatsApp Cloud API responded with HTTP :status.',
    ],
];

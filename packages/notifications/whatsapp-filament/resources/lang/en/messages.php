<?php

declare(strict_types=1);

return [
    'nav' => 'WhatsApp Cloud API',
    'title' => 'WhatsApp Cloud API Credentials',
    'subtitle' => 'Configure sender Phone Number ID, encrypted token, and default template per site.',
    'sections' => [
        'context' => 'Site & connection',
        'template' => 'Default template',
        'secret' => 'Access token (encrypted)',
    ],
    'fields' => [
        'site_id' => 'Site',
        'phone_number_id' => 'Meta Phone Number ID',
        'graph_base_url' => 'Graph API Base URL',
        'graph_version' => 'Graph API Version',
        'default_template_name' => 'Template name',
        'default_template_language' => 'Template language',
        'token' => 'Meta access token',
        'token_helper' => 'Stored tokens are never displayed. Leave blank to keep the current token.',
        'test_phone' => 'Test recipient phone',
        'test_body' => 'Test message body',
    ],
    'actions' => [
        'save' => 'Save configuration',
        'send_test' => 'Send test',
    ],
    'messages' => [
        'saved' => 'WhatsApp credentials saved.',
        'token_configured' => 'Access token stored in encrypted vault.',
        'token_missing' => 'No access token stored for this site.',
        'test_sent' => 'Test message sent to :recipient.',
        'test_failed' => 'Could not send test message.',
        'incomplete' => 'Configure Phone Number ID and token before sending a test.',
    ],
];

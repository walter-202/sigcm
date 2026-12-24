<?php

declare(strict_types=1);

return [
    'default_locale' => env('VOICE_FORM_FILL_LOCALE', 'es-BO'),
    'transcription_mode' => env('VOICE_FORM_FILL_MODE', 'browser'),
    'min_confidence' => (float) env('VOICE_FORM_FILL_MIN_CONFIDENCE', 0.0),
];

<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill\Exceptions;

use RuntimeException;

final class ModelTranscriptionNotImplemented extends RuntimeException
{
    public function __construct(?string $message = null)
    {
        parent::__construct($message ?? (string) __('voice-form-fill::messages.errors.model_transcription_unsupported'));
    }
}

<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill\Exceptions;

use RuntimeException;

final class UnknownFormException extends RuntimeException
{
    public function __construct(string $formId)
    {
        parent::__construct((string) __('voice-form-fill::messages.errors.unknown_form', ['form' => $formId]));
    }
}

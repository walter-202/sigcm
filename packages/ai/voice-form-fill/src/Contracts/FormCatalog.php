<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill\Contracts;

use Walter\VoiceFormFill\Exceptions\UnknownFormException;
use Walter\VoiceFormFill\Protocol\FormDefinition;

interface FormCatalog
{
    /**
     * @throws UnknownFormException
     */
    public function get(string $formId): FormDefinition;

    public function has(string $formId): bool;
}

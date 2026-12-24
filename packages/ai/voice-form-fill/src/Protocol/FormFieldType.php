<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill\Protocol;

enum FormFieldType: string
{
    case String = 'string';
    case Text = 'text';
    case Integer = 'integer';
    case Decimal = 'decimal';
    case Boolean = 'boolean';
    case Date = 'date';
    case Email = 'email';
    case Tel = 'tel';
    case Enum = 'enum';
}

<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Sexo registrado en la ficha del paciente (RN-03).
 */
enum Sex: string implements HasLabel
{
    case Female = 'F';
    case Male = 'M';
    case Other = 'OTRO';
    case NotInformed = 'NO_INFORMADO';

    public function getLabel(): string
    {
        return __("enums.sex.{$this->value}");
    }
}

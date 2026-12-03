<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Tipo de documento de identidad del paciente (RN-03).
 *
 * Solo se aceptan CI y pasaporte; el CHECK de `patients` impone la misma
 * restricción en la base.
 */
enum DocumentType: string implements HasLabel
{
    case Ci = 'CI';
    case Passport = 'PASAPORTE';

    public function getLabel(): string
    {
        return __("enums.document_type.{$this->value}");
    }

    /**
     * El celular boliviano solo aplica a la cédula; el pasaporte usa formato
     * internacional.
     */
    public function usesBolivianMobile(): bool
    {
        return $this === self::Ci;
    }

    /**
     * Etiqueta corta para tablas y filtros.
     */
    public function shortLabel(): string
    {
        return $this === self::Ci ? 'CI' : 'Pasaporte';
    }
}

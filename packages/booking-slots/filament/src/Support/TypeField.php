<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Support;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;

/**
 * Campos de tipo polimórfico (`resource_type`, `scope_type`, `service_type`).
 *
 * Con tipos configurados en el paquete se muestra un `Select` con las claves; sin ellos, un
 * `TextInput` libre, porque el paquete no conoce los modelos de la app y no debe inventarlos.
 */
final class TypeField
{
    /** @param array<string, mixed> $types */
    public static function make(string $name, string $label, array $types, bool $isLive = true): Select|TextInput
    {
        if ($types === []) {
            return TextInput::make($name)
                ->label($label)
                ->required()
                ->maxLength(255);
        }

        $select = Select::make($name)
            ->label($label)
            ->options(ResourceOptions::typeOptions($types))
            ->required()
            ->native(false)
            ->when($isLive, static fn (Select $select): Select => $select->live());

        return $select;
    }
}

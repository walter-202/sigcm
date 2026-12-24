<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Support;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;

/**
 * Campo para una clave polimórfica (`resource_id`, `scope_id`, `service_id`).
 *
 * Si la app configuró algún modelo en `booking-slots.resource_options` (o el equivalente de
 * ámbito/servicio), se muestra un `Select` con búsqueda sobre esos modelos. Si no configuró
 * ninguno, un `TextInput` numérico: el paquete no adivina modelos ni pide ids que no existen.
 */
final class LookupField
{
    /**
     * @param  array<string, array{model?: class-string, label?: string, search?: array<string>}>  $types
     * @param  string  $typeField  nombre del campo hermano que guarda el tipo
     */
    public static function make(
        string $name,
        string $label,
        array $types,
        string $typeField,
        bool $required = true,
    ): Select|TextInput {
        if (! self::hasAnyModel($types)) {
            return TextInput::make($name)
                ->label($label)
                ->numeric()
                ->required($required);
        }

        return Select::make($name)
            ->label($label)
            ->searchable()
            ->required($required)
            ->options(static fn (Get $get): array => ResourceOptions::options($types, self::typeOf($get, $typeField)))
            ->getSearchResultsUsing(static fn (Get $get, ?string $search): array => ResourceOptions::search($types, self::typeOf($get, $typeField), $search))
            ->getOptionLabelUsing(static fn (Get $get, int|string|null $value): ?string => ResourceOptions::labelForId($types, self::typeOf($get, $typeField), $value));
    }

    /** @param array<string, array{model?: class-string}> $types */
    private static function hasAnyModel(array $types): bool
    {
        foreach (array_keys($types) as $type) {
            if (ResourceOptions::hasModel($types, (string) $type)) {
                return true;
            }
        }

        return false;
    }

    private static function typeOf(Get $get, string $field): ?string
    {
        $type = $get($field);

        return is_string($type) && $type !== '' ? $type : null;
    }
}

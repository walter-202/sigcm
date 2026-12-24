<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Resources\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Autorización de los recursos genéricos.
 *
 * Si la app registra una policy para el modelo, se respeta (`viewAny`, `create`, `update`,
 * `delete`). Sin policy el recurso queda abierto a quien ya entra al panel: el paquete no
 * puede conocer los roles de la app, y las pantallas son opcionales.
 */
trait AuthorizesWithPolicy
{
    public static function canViewAny(): bool
    {
        return static::allows('viewAny');
    }

    public static function canCreate(): bool
    {
        return static::allows('create');
    }

    public static function canEdit(Model $record): bool
    {
        return static::allows('update', $record);
    }

    public static function canDelete(Model $record): bool
    {
        return static::allows('delete', $record);
    }

    protected static function allows(string $ability, ?Model $record = null): bool
    {
        if (Gate::getPolicyFor(static::getModel()) === null) {
            return true;
        }

        return static::getAuthorizationResponse($ability, $record)->allowed();
    }
}

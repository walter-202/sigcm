<?php

declare(strict_types=1);

namespace App\Support\Formatting;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Formatos de fecha de las vistas que no pasan por Filament.
 *
 * Las impresiones (`resources/views/print/**`) no usan el proveedor de formatos
 * de Filament, así que comparten aquí la zona de la clínica y los formatos
 * `d/m/Y` y `d/m/Y H:i` para no depender de la zona del servidor.
 */
final class PrintableFormat
{
    public const string DATE_FORMAT = 'd/m/Y';

    public const string DATE_TIME_FORMAT = 'd/m/Y H:i';

    public static function timezone(): string
    {
        return (string) config('app.timezone', 'America/La_Paz');
    }

    /**
     * Fecha y hora en la zona de la clínica; `null` se muestra como `$fallback`.
     */
    public static function dateTime(CarbonInterface|string|null $moment, ?string $fallback = null): string
    {
        $local = self::toLocal($moment);

        return $local === null
            ? ($fallback ?? '—')
            : $local->format(self::DATE_TIME_FORMAT);
    }

    /**
     * Fecha sin hora en la zona de la clínica.
     */
    public static function date(CarbonInterface|string|null $moment, ?string $fallback = null): string
    {
        $local = self::toLocal($moment);

        return $local === null
            ? ($fallback ?? '—')
            : $local->format(self::DATE_FORMAT);
    }

    private static function toLocal(CarbonInterface|string|null $moment): ?CarbonImmutable
    {
        if (blank($moment)) {
            return null;
        }

        if ($moment instanceof CarbonInterface) {
            return CarbonImmutable::instance($moment)->setTimezone(self::timezone());
        }

        return CarbonImmutable::parse($moment, self::timezone())->setTimezone(self::timezone());
    }
}

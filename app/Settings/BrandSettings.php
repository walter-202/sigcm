<?php

declare(strict_types=1);

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

/**
 * Identidad visual del panel (#35, decisión D10: los valores actuales quedan
 * configurables, sin cambiar el aspecto por defecto).
 */
class BrandSettings extends Settings
{
    /**
     * Nombre del sistema sobre la marca y en el título del panel.
     */
    public string $name = 'SIGCM · Gestión Clínica Médica';

    /**
     * Ruta pública del logo (relativa a `public/`).
     */
    public ?string $logo_path = null;

    /**
     * Ruta pública del favicon (relativa a `public/`).
     */
    public ?string $favicon_path = null;

    /**
     * Color primario del panel, en hexadecimal. Coincide con `Color::Teal[500]`
     * de Filament, que es el que ya usa el tema.
     */
    public string $primary_color = '#0d9488';

    /**
     * Nombre por defecto del sistema (lo comparte la migración de siembra).
     */
    public static function defaultName(): string
    {
        return 'SIGCM · Gestión Clínica Médica';
    }

    public static function group(): string
    {
        return 'brand';
    }
}

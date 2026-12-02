<?php

declare(strict_types=1);

namespace App\Providers;

use Filament\Forms\Components\DateTimePicker;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Support\ServiceProvider;

/**
 * Formatos de fecha y hora de toda la interfaz Filament.
 *
 * La app muestra fechas en `d/m/Y` y `d/m/Y H:i`; centralizar el formato aquí
 * evita repetir el literal en cada columna, entrada, filtro y selector. Los
 * componentes siguen usando `->dateTime()` / `->date()` / `->time()` sin
 * argumentos y este provider resuelve el formato y la zona horaria.
 *
 * Vive fuera de AppServiceProvider a propósito: ese archivo concentra la
 * auditoría y pertenece a otro carril.
 */
final class FilamentDateFormattingServiceProvider extends ServiceProvider
{
    public const string DATE_FORMAT = 'd/m/Y';

    public const string DATE_TIME_FORMAT = 'd/m/Y H:i';

    public const string DATE_TIME_WITH_SECONDS_FORMAT = 'd/m/Y H:i:s';

    public const string TIME_FORMAT = 'H:i';

    public function boot(): void
    {
        $this->configurePickers();
        $this->configureTables();
        $this->configureSchemas();
    }

    /**
     * Zona de la clínica: la misma que usa la aplicación y PostgreSQL.
     */
    public static function timezone(): string
    {
        return (string) config('app.timezone', 'America/La_Paz');
    }

    /**
     * Selectores de fecha y hora: control propio de Filament, porque el nativo
     * del navegador impone el formato y el idioma del sistema del usuario.
     */
    private function configurePickers(): void
    {
        DateTimePicker::configureUsing(fn (DateTimePicker $picker): DateTimePicker => $picker
            ->native(false)
            ->seconds(false)
            ->timezone(self::timezone())
            ->defaultDateDisplayFormat(self::DATE_FORMAT)
            ->defaultDateTimeDisplayFormat(self::DATE_TIME_FORMAT)
            ->defaultDateTimeWithSecondsDisplayFormat(self::DATE_TIME_WITH_SECONDS_FORMAT)
            ->defaultTimeDisplayFormat(self::TIME_FORMAT)
            ->defaultTimeWithSecondsDisplayFormat('H:i:s'));
    }

    /**
     * Columnas de tabla: `->date()`, `->dateTime()` y `->time()` sin argumentos.
     */
    private function configureTables(): void
    {
        Table::configureUsing(fn (Table $table): Table => $table
            ->defaultDateDisplayFormat(self::DATE_FORMAT)
            ->defaultDateTimeDisplayFormat(self::DATE_TIME_FORMAT)
            ->defaultTimeDisplayFormat(self::TIME_FORMAT));
    }

    /**
     * Entradas de infolist: mismo formato que las columnas de tabla.
     */
    private function configureSchemas(): void
    {
        Schema::configureUsing(fn (Schema $schema): Schema => $schema
            ->defaultDateDisplayFormat(self::DATE_FORMAT)
            ->defaultDateTimeDisplayFormat(self::DATE_TIME_FORMAT)
            ->defaultTimeDisplayFormat(self::TIME_FORMAT));
    }
}

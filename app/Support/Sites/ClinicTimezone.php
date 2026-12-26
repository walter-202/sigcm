<?php

declare(strict_types=1);

namespace App\Support\Sites;

use App\Models\Site;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Scoped;
use Throwable;

/**
 * Zona horaria operativa de la clínica.
 *
 * **Hoy todas las sedes son de Bolivia**, así que la zona es una sola:
 * `America/La_Paz` (UTC-4, sin horario de verano). Este es el **punto único** de
 * lectura: cuando una sede pueda estar en otra zona, basta con que
 * {@see self::forSite()} devuelva la zona de la sede y que los llamadores usen
 * `forCurrentSite()` en lugar de `app()`.
 *
 * PostgreSQL guarda `timestamptz`, es decir el **instante**; la conversión a
 * hora local ocurre siempre aquí, en la app.
 */
#[Scoped]
final class ClinicTimezone
{
    /** @var array<int,string> Zonas de la sede elegida durante esta petición. */
    private array $currentZones = [];

    public const string DEFAULT = 'America/La_Paz';

    /**
     * Zona de la aplicación (la del `.env`), con respaldo a La Paz.
     */
    public function app(): string
    {
        $configured = (string) config('app.timezone', self::DEFAULT);

        return $configured !== '' ? $configured : self::DEFAULT;
    }

    /**
     * Zona de una sede concreta.
     *
     * Hoy devuelve siempre la de la app: las sedes son de Bolivia. El parámetro
     * existe para que el cambio futuro (una sede en otro país) no obligue a
     * reescribir los llamadores.
     */
    public function forSite(Site|int|null $site = null): string
    {
        if ($site === null) {
            return $this->app();
        }

        $record = $site instanceof Site ? $site : Site::query()->find($site);

        if ($record === null) {
            return $this->app();
        }

        $timezone = (string) $record->getAttribute('timezone');

        return $this->isValid($timezone) ? $timezone : $this->app();
    }

    /**
     * Zona de la sede actual de la sesión, o la de la app si no hay una elegida.
     *
     * @see CurrentSite
     */
    public function forCurrentSite(): string
    {
        try {
            $siteId = app(CurrentSite::class)->id();
        } catch (Throwable) {
            return $this->app();
        }

        if ($siteId === null) {
            return $this->app();
        }

        return $this->currentZones[$siteId] ??= $this->forSite($siteId);
    }

    /**
     * Ahora mismo, en la zona de la sede actual.
     */
    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now($this->forCurrentSite());
    }

    /**
     * Medianoches de la sede, con el desplazamiento explícito para timestamptz.
     * Los parámetros DateTime de Laravel pierden el desplazamiento al formatearse.
     *
     * @return array{string, string} Inicio incluido y fin excluido.
     */
    public function todayBounds(): array
    {
        $start = $this->now()->startOfDay();

        return [$start->toIso8601String(), $start->addDay()->toIso8601String()];
    }

    private function isValid(string $timezone): bool
    {
        return $timezone !== '' && in_array($timezone, timezone_identifiers_list(), true);
    }
}

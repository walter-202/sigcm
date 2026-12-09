<?php

declare(strict_types=1);

namespace Walter\Cobros\Filament;

use Closure;
use Filament\Contracts\Plugin;
use Filament\Panel;
use Filament\Support\Icons\Heroicon;
use Walter\Cobros\Filament\Pages\CobrosCredentials;
use Walter\Cobros\Filament\Resources\Credentials\CredentialResource;
use Walter\Cobros\Filament\Resources\Notices\ReceivedNoticeResource;

/**
 * Plugin de Filament del módulo de cobros.
 *
 * Se registra en el panel sin tocar su configuración:
 *
 * ```php
 * Filament::getPanel('admin')->plugin(CobrosPlugin::make());
 * ```
 *
 * El plugin solo añade pantallas: no cambia el panel, los recursos de la app ni
 * el orden del menú. Las credenciales viven fuera de la navegación del panel
 * porque son administración de secretos y se abren desde su propia página.
 */
class CobrosPlugin implements Plugin
{
    protected ?string $navigationGroup = null;

    protected ?string $navigationLabel = null;

    protected ?Closure $chargesIndexUrl = null;

    public static function make(): static
    {
        return app(static::class);
    }

    public function getId(): string
    {
        return 'filament-cobros';
    }

    /**
     * Grupo de navegación del recurso de avisos recibidos.
     */
    public function navigationGroup(string|Closure|null $group): static
    {
        $this->navigationGroup = $group instanceof Closure ? $group() : $group;

        return $this;
    }

    public function getNavigationGroup(): ?string
    {
        return $this->navigationGroup;
    }

    public function navigationLabel(string|Closure|null $label): static
    {
        $this->navigationLabel = $label instanceof Closure ? $label() : $label;

        return $this;
    }

    public function getNavigationLabel(): ?string
    {
        return $this->navigationLabel;
    }

    public function chargesIndexUrl(?Closure $resolver): static
    {
        $this->chargesIndexUrl = $resolver;

        return $this;
    }

    public function getChargesIndexUrl(): ?string
    {
        if ($this->chargesIndexUrl === null) {
            return null;
        }

        $url = ($this->chargesIndexUrl)();

        return is_string($url) && $url !== '' ? $url : null;
    }

    public function register(Panel $panel): void
    {
        $panel->resources([
            ReceivedNoticeResource::class,
        ]);

        $panel->pages([
            CobrosCredentials::class,
        ]);
    }

    public function boot(Panel $panel): void
    {
        // Nada que enganchar: el plugin no intercepta peticiones ni modifica
        // componentes de la app.
    }

    /**
     * Icono del ítem «Credenciales» en el menú de administración.
     */
    public static function credentialsIcon(): Heroicon
    {
        return Heroicon::OutlinedKey;
    }

    /**
     * Icono de los avisos recibidos.
     */
    public static function noticesIcon(): Heroicon
    {
        return Heroicon::OutlinedInboxArrowDown;
    }

    /**
     * Recurso de credenciales (se registra aparte, solo visible para super_admin).
     *
     * @return class-string<CredentialResource>
     */
    public static function credentialsResource(): string
    {
        return CredentialResource::class;
    }
}

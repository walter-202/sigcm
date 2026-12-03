<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco;

use Illuminate\Support\ServiceProvider;

/**
 * Esqueleto del driver Baneco (QR Simple).
 *
 * La tanda 2 lo rellena con el cliente HTTP, el cifrado propio y el driver; aquí
 * solo existe para que `composer.json` de sigcm pueda requerirlo desde ya y ese
 * carril no tenga que tocar Composer.
 */
final class BanecoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        //
    }
}

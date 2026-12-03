<?php

declare(strict_types=1);

namespace Walter\Cobros\Support;

/**
 * Resuelve el tenant actual para el paquete de cobros.
 *
 * La app anfitriona registra una implementación en el contenedor (en sigcm,
 * `CurrentSite`); el paquete no importa nada de `App\`.
 */
interface TenantResolver
{
    /**
     * Tenant de la petición o `null` cuando no aplica (todas las sedes, consola).
     */
    public function currentId(): ?int;
}

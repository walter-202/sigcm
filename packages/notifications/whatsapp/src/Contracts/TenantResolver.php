<?php

declare(strict_types=1);

namespace Walter\WhatsApp\Contracts;

/**
 * Resuelve el identificador de sede/tenant actual sin acoplar a modelos de la app anfitriona.
 */
interface TenantResolver
{
    public function currentId(): ?int;
}

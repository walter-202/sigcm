<?php

declare(strict_types=1);

namespace Walter\Cobros\Exceptions;

use RuntimeException;

/**
 * Base de las excepciones tipadas del paquete.
 *
 * Los drivers nunca lanzan `ValidationException`: usan esta jerarquía para que
 * el núcleo decida qué hacer (reintentar, marcar revisión, avisar al usuario).
 */
abstract class CobrosException extends RuntimeException
{
    /**
     * Datos no secretos para el log o la UI.
     *
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return [];
    }
}

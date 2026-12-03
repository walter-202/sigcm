<?php

declare(strict_types=1);

namespace Walter\Cobros\Enums;

/**
 * Veredicto sobre un aviso del banco.
 */
enum WebhookVerdict: string
{
    /** Firma válida: se puede procesar, pero igual se consulta el estado. */
    case Signed = 'signed';

    /** Sin firma válida: solo sirve como señal para consultar. */
    case UnsignedNeedsPoll = 'unsigned_needs_poll';

    /** Firma inválida o ventana de tiempo vencida: se descarta. */
    case Invalid = 'invalid';
}

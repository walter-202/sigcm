<?php

declare(strict_types=1);

namespace BookingSlots\Core\Enums;

/**
 * Alcance de una excepción:
 *  - Global: todo el sistema (feriado nacional).
 *  - Scope: una sede (sigcm) o una clínica (clinic, multi-tenant).
 *  - Resource: un recurso agendable (médico en sigcm, servicio en clinic, consultorio...).
 */
enum ExceptionScope: string
{
    case Global = 'global';
    case Scope = 'scope';
    case Resource = 'resource';
}

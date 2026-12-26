<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Models\AccessEvent;
use App\Models\User;
use App\Support\Sites\CurrentSite;

/**
 * Una fila por apertura autorizada. Nunca copia diagnósticos, nombres de
 * pacientes, URLs, búsquedas ni contenido de documentos al registro.
 */
final class ClinicalAccess
{
    public static function record(
        User $user,
        int $patientId,
        string $resource,
        ?int $recordId,
        string $action = 'view',
    ): void {
        AccessEvent::query()->insert([
            'actor_user_id' => $user->getKey(),
            'actor_roles' => $user->getRoleNames()->sort()->implode(', '),
            'site_id' => app(CurrentSite::class)->resolveId($user),
            'patient_id' => $patientId,
            'resource' => $resource,
            'record_id' => $recordId,
            'action' => $action,
        ]);
    }
}

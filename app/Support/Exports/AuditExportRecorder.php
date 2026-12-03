<?php

declare(strict_types=1);

namespace App\Support\Exports;

use App\Filament\Exports\AuditEventExporter;
use App\Models\AuditEvent;
use Filament\Actions\Exports\Models\Export;

/**
 * Registra en `audit_events` que un super_admin exportó la bitácora.
 *
 * Contrato del evento (lo consume la bitácora legible):
 * - `entity_name`: tabla exportada, siempre `audit_events`.
 * - `entity_id`: id del `Export` de Filament (identifica la descarga concreta).
 * - `operation`: `EXPORT`, valor habilitado por la migración que amplía el CHECK.
 * - `changed_fields`: `{"exported_entity": "audit_events", "row_count": N}`.
 *
 * El formato (CSV/XLSX) lo elige el usuario en el modal y Filament no lo
 * persiste en `exports`, por eso no forma parte del evento.
 */
final class AuditExportRecorder
{
    public const string OPERATION = 'EXPORT';

    public const string EXPORTED_ENTITY = 'audit_events';

    public static function register(Export $export): void
    {
        $actorUserId = $export->user_id;

        if (($export->exporter !== AuditEventExporter::class) || blank($actorUserId)) {
            return;
        }

        // Idempotente: `completed_at` puede tocarse más de una vez y el evento
        // debe quedar registrado una sola vez por export.
        $alreadyRegistered = AuditEvent::query()
            ->where('entity_name', self::EXPORTED_ENTITY)
            ->where('entity_id', $export->getKey())
            ->where('operation', self::OPERATION)
            ->exists();

        if ($alreadyRegistered) {
            return;
        }

        AuditEvent::query()->create([
            'actor_user_id' => $actorUserId,
            'entity_name' => self::EXPORTED_ENTITY,
            'entity_id' => $export->getKey(),
            'operation' => self::OPERATION,
            'changed_fields' => [
                'exported_entity' => self::EXPORTED_ENTITY,
                'row_count' => $export->total_rows,
            ],
            'occurred_at' => now(),
        ]);
    }
}

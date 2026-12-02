<?php

declare(strict_types=1);

namespace App\Support\Appointments;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use Illuminate\Support\Facades\DB;

/**
 * Deja constancia del motivo de un cambio de estado en `audit_events`.
 *
 * El trigger de `appointments` ya audita la transición, pero solo guarda el
 * estado anterior y el nuevo; no conoce el motivo escrito por la persona. Este
 * helper agrega un evento hermano con `{reason, previous_status, new_status}`
 * respetando el CHECK de `audit_events` (operation ∈ INSERT/UPDATE/DELETE/SIGN/AMEND
 * y `changed_fields` como objeto JSONB).
 */
final class AppointmentAuditTrail
{
    /**
     * Registra el motivo dentro de la transacción en curso del llamador.
     */
    public static function recordReason(
        Appointment $appointment,
        ?int $actorUserId,
        AppointmentStatus $previousStatus,
        AppointmentStatus $newStatus,
        string $reason,
    ): void {
        DB::table('audit_events')->insert([
            'actor_user_id' => $actorUserId,
            'entity_name' => 'appointments',
            'entity_id' => (int) $appointment->getKey(),
            'operation' => 'UPDATE',
            'changed_fields' => json_encode([
                'reason' => $reason,
                'previous_status' => $previousStatus->value,
                'new_status' => $newStatus->value,
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'occurred_at' => now(),
        ]);
    }
}

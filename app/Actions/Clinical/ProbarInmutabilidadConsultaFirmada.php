<?php

declare(strict_types=1);

namespace App\Actions\Clinical;

use Illuminate\Support\Facades\DB;

/**
 * Ejecuta una actualización intencional sobre una consulta firmada para
 * demostrar el bloqueo de inmutabilidad en PostgreSQL.
 */
final class ProbarInmutabilidadConsultaFirmada
{
    public function handle(int $consultationId): void
    {
        DB::connection()->update(
            'UPDATE medical_consultations SET chief_complaint = ? WHERE id = ?',
            ['Intento de alteración post-firma (prueba de trigger)', $consultationId],
        );
    }
}

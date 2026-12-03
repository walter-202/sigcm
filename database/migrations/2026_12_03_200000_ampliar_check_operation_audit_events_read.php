<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const string CONSTRAINT = 'ck_audit_operation';

    /**
     * Amplía el CHECK de `audit_events.operation` con `READ`.
     *
     * La historia clínica es compartida entre sedes (decisión P1-M): un médico
     * puede consultar la historia de un paciente atendido en otra sede, y esa
     * lectura deja rastro. Es una migración no destructiva: reemplaza la
     * restricción por una versión más permisiva sin tocar datos ni el trigger
     * append-only (`trg_inmutabilidad_audit_events`, que solo bloquea
     * UPDATE/DELETE).
     */
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared('ALTER TABLE audit_events DROP CONSTRAINT IF EXISTS '.self::CONSTRAINT);
        DB::unprepared(
            'ALTER TABLE audit_events ADD CONSTRAINT '.self::CONSTRAINT
            ." CHECK(operation IN ('INSERT','UPDATE','DELETE','SIGN','AMEND','EXPORT','READ'))"
        );
    }

    /**
     * La tabla es append-only: si ya hay lecturas auditadas, no se puede volver
     * al CHECK anterior sin borrar bitácora, así que el rollback queda sin efecto.
     */
    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $hasReadEvents = DB::table('audit_events')->where('operation', 'READ')->exists();

        if ($hasReadEvents) {
            return;
        }

        DB::unprepared('ALTER TABLE audit_events DROP CONSTRAINT IF EXISTS '.self::CONSTRAINT);
        DB::unprepared(
            'ALTER TABLE audit_events ADD CONSTRAINT '.self::CONSTRAINT
            ." CHECK(operation IN ('INSERT','UPDATE','DELETE','SIGN','AMEND','EXPORT'))"
        );
    }
};

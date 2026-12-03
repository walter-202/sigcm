<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const CONSTRAINT = 'ck_audit_operation';

    /**
     * Amplía el CHECK de `audit_events.operation` con el valor EXPORT.
     *
     * Es una migración no destructiva: reemplaza la restricción por una versión
     * más permisiva, sin tocar datos ni el trigger append-only
     * (`trg_inmutabilidad_audit_events`, que solo bloquea UPDATE/DELETE).
     */
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared('ALTER TABLE audit_events DROP CONSTRAINT IF EXISTS '.self::CONSTRAINT);
        DB::unprepared(
            'ALTER TABLE audit_events ADD CONSTRAINT '.self::CONSTRAINT
            ." CHECK(operation IN ('INSERT','UPDATE','DELETE','SIGN','AMEND','EXPORT'))"
        );
    }

    /**
     * La tabla es append-only: si ya hay eventos EXPORT, no se puede volver al
     * CHECK anterior sin borrar bitácora, así que el rollback queda sin efecto.
     */
    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $hasExportEvents = DB::table('audit_events')->where('operation', 'EXPORT')->exists();

        if ($hasExportEvents) {
            return;
        }

        DB::unprepared('ALTER TABLE audit_events DROP CONSTRAINT IF EXISTS '.self::CONSTRAINT);
        DB::unprepared(
            'ALTER TABLE audit_events ADD CONSTRAINT '.self::CONSTRAINT
            ." CHECK(operation IN ('INSERT','UPDATE','DELETE','SIGN','AMEND'))"
        );
    }
};

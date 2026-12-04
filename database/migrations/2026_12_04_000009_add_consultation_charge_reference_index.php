<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Un cobro por consulta (F10, P0-C).
 *
 * La referencia `CONSULTA-{id}` identifica el cobro generado al firmar una
 * consulta directa. El índice único parcial impide que dos firmas simultáneas
 * creen dos cobros para la misma consulta; los cobros manuales (`MANUAL-…`) y de
 * cita (`CITA-…`) quedan fuera del índice.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            "CREATE UNIQUE INDEX cobros_charges_consultation_reference_unique
             ON cobros_charges (reference)
             WHERE reference LIKE 'CONSULTA-%'"
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS cobros_charges_consultation_reference_unique');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Instala el esquema base de SIGCM en PostgreSQL si aún no fue cargado.
     */
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        if (Schema::hasTable('patients')) {
            return;
        }

        $sqlBase = base_path('sql/01_base_de_datos_e_inserts.sql');

        if (is_file($sqlBase)) {
            $sql = (string) file_get_contents($sqlBase);

            // En producción solo se instala el DDL; las cuentas y datos demo
            // quedan restringidos a local y testing.
            if (app()->environment('production')) {
                $marker = '-- Datos clínicos iniciales realistas';
                $position = strpos($sql, $marker);

                if ($position !== false) {
                    $sql = substr($sql, 0, $position);
                }
            }

            if (trim($sql) !== '') {
                DB::unprepared($sql);
            }
        }

        $sqlObjects = base_path('sql/02_triggers_procedimientos_vistas_dcl.sql');

        if (is_file($sqlObjects)) {
            DB::unprepared((string) file_get_contents($sqlObjects));
        }
    }

    /**
     * No destruye tablas clínicas desde rollback automático.
     */
    public function down(): void
    {
        // Conservación deliberada de tablas clínicas e historial.
    }
};

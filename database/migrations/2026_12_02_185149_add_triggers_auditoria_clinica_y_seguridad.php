<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Tablas clínicas y de seguridad que pasan a dejar rastro en audit_events.
     *
     * @var array<int, string>
     */
    private const AUDITED_TABLES = [
        'patient_medications',
        'clinical_orders',
        'referrals',
        'follow_up_plans',
        'care_plans',
        'care_plan_activities',
        'clinical_observations',
        'consultation_diagnoses',
        'users',
        'doctors',
        'roles',
        'role_has_permissions',
        'model_has_roles',
        'model_has_permissions',
    ];

    private const INICIO = '-- >>> auditoria-extendida';

    private const FIN = '-- <<< auditoria-extendida';

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        // El DDL canónico vive en sql/02 (bloque 2.8). La instalación nueva ya lo
        // aplica al crear el esquema; aquí se reaplica de forma idempotente para
        // bases que se crearon antes de este cambio.
        $sql = $this->bloqueAuditoriaExtendida();

        if ($sql !== '') {
            DB::unprepared($sql);
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::AUDITED_TABLES as $table) {
            DB::statement("DROP TRIGGER IF EXISTS trg_auditoria_{$table} ON {$table}");
        }

        DB::statement('DROP FUNCTION IF EXISTS fn_auditoria_registro_generico()');
        DB::statement('DROP FUNCTION IF EXISTS fn_auditoria_valores(JSONB, TEXT[])');
        DB::statement('DROP FUNCTION IF EXISTS fn_auditoria_campos_cambiados(JSONB, JSONB)');
        DB::statement('DROP FUNCTION IF EXISTS fn_auditoria_columnas_permitidas(TEXT)');
    }

    /**
     * Extrae el bloque de auditoría extendida del script SQL canónico para no duplicar el DDL.
     */
    private function bloqueAuditoriaExtendida(): string
    {
        $script = base_path('sql/02_triggers_procedimientos_vistas_dcl.sql');

        if (! is_file($script)) {
            return '';
        }

        $contenido = (string) file_get_contents($script);
        $inicio = strpos($contenido, self::INICIO);

        if ($inicio === false) {
            return '';
        }

        $inicio += strlen(self::INICIO);
        $fin = strpos($contenido, self::FIN, $inicio);

        if ($fin === false) {
            return '';
        }

        return trim(substr($contenido, $inicio, $fin - $inicio));
    }
};

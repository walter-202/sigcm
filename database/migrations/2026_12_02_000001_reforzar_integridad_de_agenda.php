<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Refuerza la agenda en PostgreSQL 17: admite el estado `expired`, impide que un
     * paciente tenga dos citas activas solapadas y rechaza médicos o pacientes
     * inactivos al crear o mover una cita.
     */
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared('CREATE EXTENSION IF NOT EXISTS btree_gist');

        // Permite que los procesos automáticos (comando de vencidas, migraciones)
        // se auditen como "sistema" en lugar de atribuirse al creador de la cita.
        DB::unprepared(
            "CREATE OR REPLACE FUNCTION fn_auditoria_citas()
             RETURNS TRIGGER
             LANGUAGE plpgsql
             AS $$
             DECLARE
                 v_actor_user_id BIGINT;
                 v_is_system BOOLEAN;
             BEGIN
                 v_is_system := COALESCE(current_setting('app.system_actor', true) = '1', FALSE);

                 IF v_is_system THEN
                     v_actor_user_id := NULL;
                 ELSE
                     v_actor_user_id := COALESCE(
                         NULLIF(current_setting('app.current_user_id', true), '')::BIGINT,
                         NEW.created_by_user_id
                     );
                 END IF;

                 IF TG_OP = 'INSERT' THEN
                     INSERT INTO audit_events (actor_user_id, entity_name, entity_id, operation, changed_fields, occurred_at)
                     VALUES (
                         v_actor_user_id,
                         'appointments',
                         NEW.id,
                         'INSERT',
                         jsonb_build_object(
                             'status', NEW.status,
                             'starts_at', NEW.starts_at,
                             'ends_at', NEW.ends_at,
                             'doctor_id', NEW.doctor_id,
                             'db_user', CURRENT_USER
                         ),
                         CURRENT_TIMESTAMP
                     );
                 ELSIF TG_OP = 'UPDATE' THEN
                     IF OLD.status IS DISTINCT FROM NEW.status
                        OR OLD.starts_at IS DISTINCT FROM NEW.starts_at
                        OR OLD.ends_at IS DISTINCT FROM NEW.ends_at THEN
                         INSERT INTO audit_events (actor_user_id, entity_name, entity_id, operation, changed_fields, occurred_at)
                         VALUES (
                             v_actor_user_id,
                             'appointments',
                             NEW.id,
                             'UPDATE',
                             jsonb_build_object(
                                 'previous_status', OLD.status,
                                 'new_status', NEW.status,
                                 'previous_start', OLD.starts_at,
                                 'new_start', NEW.starts_at,
                                 'previous_end', OLD.ends_at,
                                 'new_end', NEW.ends_at,
                                 'system_actor', v_is_system,
                                 'db_user', CURRENT_USER
                             ),
                             CURRENT_TIMESTAMP
                         );
                     END IF;
                 END IF;

                 RETURN NEW;
             END;
             $$"
        );

        DB::unprepared('ALTER TABLE appointments DROP CONSTRAINT IF EXISTS ck_appointment_status');
        DB::unprepared(
            "ALTER TABLE appointments
             ADD CONSTRAINT ck_appointment_status
             CHECK (status IN ('pending','confirmed','checked_in','completed','cancelled','no_show','expired'))"
        );

        DB::unprepared('DROP TRIGGER IF EXISTS trg_validar_recursos_cita ON appointments');
        DB::unprepared(
            "CREATE OR REPLACE FUNCTION fn_validar_recursos_cita()
             RETURNS TRIGGER
             LANGUAGE plpgsql
             AS $$
             BEGIN
                 -- Una transición de estado no revalida recursos: un médico dado de
                 -- baja después de agendar no debe bloquear el cierre de su agenda.
                 IF TG_OP = 'UPDATE'
                    AND NEW.doctor_id = OLD.doctor_id
                    AND NEW.patient_id = OLD.patient_id
                    AND NEW.starts_at = OLD.starts_at
                    AND NEW.ends_at = OLD.ends_at THEN
                     RETURN NEW;
                 END IF;

                 IF NOT EXISTS (SELECT 1 FROM doctors WHERE id = NEW.doctor_id AND is_active) THEN
                     RAISE EXCEPTION 'Error de integridad en agenda: el médico ID % está inactivo o no existe.', NEW.doctor_id;
                 END IF;

                 IF NOT EXISTS (SELECT 1 FROM patients WHERE id = NEW.patient_id AND is_active) THEN
                     RAISE EXCEPTION 'Error de integridad en agenda: el paciente ID % está inactivo o no existe.', NEW.patient_id;
                 END IF;

                 RETURN NEW;
             END;
             $$"
        );
        DB::unprepared(
            'CREATE TRIGGER trg_validar_recursos_cita
             BEFORE INSERT OR UPDATE ON appointments
             FOR EACH ROW
             EXECUTE FUNCTION fn_validar_recursos_cita()'
        );

        DB::unprepared('DROP TRIGGER IF EXISTS trg_validar_solapamiento_paciente ON appointments');
        DB::unprepared(
            "CREATE OR REPLACE FUNCTION fn_validar_solapamiento_paciente()
             RETURNS TRIGGER
             LANGUAGE plpgsql
             AS $$
             BEGIN
                 IF NEW.status IN ('pending', 'confirmed', 'checked_in') THEN
                     IF EXISTS (
                         SELECT 1
                         FROM appointments a
                         WHERE a.patient_id = NEW.patient_id
                           AND a.id <> COALESCE(NEW.id, -1)
                           AND a.status IN ('pending', 'confirmed', 'checked_in')
                           AND tstzrange(a.starts_at, a.ends_at, '[)') && tstzrange(NEW.starts_at, NEW.ends_at, '[)')
                     ) THEN
                         RAISE EXCEPTION 'Error de integridad en agenda: el paciente ID % ya posee una cita activa en ese horario.', NEW.patient_id;
                     END IF;
                 END IF;

                 RETURN NEW;
             END;
             $$"
        );
        DB::unprepared(
            'CREATE TRIGGER trg_validar_solapamiento_paciente
             BEFORE INSERT OR UPDATE ON appointments
             FOR EACH ROW
             EXECUTE FUNCTION fn_validar_solapamiento_paciente()'
        );

        DB::unprepared('ALTER TABLE appointments DROP CONSTRAINT IF EXISTS ex_patient_active_appointment_overlap');

        // Datos previos pueden tener al mismo paciente en dos citas activas solapadas.
        // Se conserva la cita más antigua de cada choque y las demás pasan a `expired`
        // dejando constancia del motivo en la bitácora. Todo se audita como sistema.
        DB::statement("SELECT set_config('app.system_actor', '1', true)");

        $expiredByOverlap = DB::select(
            "WITH choques AS (
                 SELECT a.id
                 FROM appointments a
                 WHERE a.status IN ('pending','confirmed','checked_in')
                   AND EXISTS (
                       SELECT 1
                       FROM appointments b
                       WHERE b.patient_id = a.patient_id
                         AND b.id < a.id
                         AND b.status IN ('pending','confirmed','checked_in')
                         AND tstzrange(b.starts_at, b.ends_at, '[)') && tstzrange(a.starts_at, a.ends_at, '[)')
                   )
             )
             UPDATE appointments a
             SET status = 'expired', updated_at = CURRENT_TIMESTAMP
             FROM choques c
             WHERE a.id = c.id
             RETURNING a.id, a.patient_id"
        );

        $overlapReason = 'Vencida por solape al migrar';

        foreach ($expiredByOverlap as $row) {
            DB::table('audit_events')->insert([
                'actor_user_id' => null,
                'entity_name' => 'appointments',
                'entity_id' => (int) $row->id,
                'operation' => 'UPDATE',
                'changed_fields' => json_encode([
                    'reason' => $overlapReason,
                    'previous_status' => 'pending|confirmed|checked_in',
                    'new_status' => 'expired',
                    'patient_id' => (int) $row->patient_id,
                ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'occurred_at' => now(),
            ]);
        }

        DB::statement("SELECT set_config('app.system_actor', '0', true)");

        DB::unprepared(
            "ALTER TABLE appointments
             ADD CONSTRAINT ex_patient_active_appointment_overlap
             EXCLUDE USING gist (
                 patient_id WITH =,
                 tstzrange(starts_at, ends_at, '[)') WITH &&
             ) WHERE (status IN ('pending','confirmed','checked_in'))"
        );
    }

    /**
     * La reversión quita el refuerzo de agenda pero conserva el estado `expired`
     * en las citas existentes para no degradarlas a un estado ambiguo.
     */
    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared('ALTER TABLE appointments DROP CONSTRAINT IF EXISTS ex_patient_active_appointment_overlap');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_validar_solapamiento_paciente ON appointments');
        DB::unprepared('DROP FUNCTION IF EXISTS fn_validar_solapamiento_paciente()');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_validar_recursos_cita ON appointments');
        DB::unprepared('DROP FUNCTION IF EXISTS fn_validar_recursos_cita()');

        // Restaura la versión de fn_auditoria_citas previa a esta migración (sin el
        // interruptor `app.system_actor`), para no dejar el esquema a medias.
        DB::unprepared(
            "CREATE OR REPLACE FUNCTION fn_auditoria_citas()
             RETURNS TRIGGER
             LANGUAGE plpgsql
             AS $$
             DECLARE
                 v_actor_user_id BIGINT;
             BEGIN
                 v_actor_user_id := COALESCE(
                     NULLIF(current_setting('app.current_user_id', true), '')::BIGINT,
                     NEW.created_by_user_id
                 );

                 IF TG_OP = 'INSERT' THEN
                     INSERT INTO audit_events (actor_user_id, entity_name, entity_id, operation, changed_fields, occurred_at)
                     VALUES (
                         v_actor_user_id,
                         'appointments',
                         NEW.id,
                         'INSERT',
                         jsonb_build_object(
                             'status', NEW.status,
                             'starts_at', NEW.starts_at,
                             'ends_at', NEW.ends_at,
                             'doctor_id', NEW.doctor_id,
                             'db_user', CURRENT_USER
                         ),
                         CURRENT_TIMESTAMP
                     );
                 ELSIF TG_OP = 'UPDATE' THEN
                     IF OLD.status IS DISTINCT FROM NEW.status
                        OR OLD.starts_at IS DISTINCT FROM NEW.starts_at
                        OR OLD.ends_at IS DISTINCT FROM NEW.ends_at THEN
                         INSERT INTO audit_events (actor_user_id, entity_name, entity_id, operation, changed_fields, occurred_at)
                         VALUES (
                             v_actor_user_id,
                             'appointments',
                             NEW.id,
                             'UPDATE',
                             jsonb_build_object(
                                 'previous_status', OLD.status,
                                 'new_status', NEW.status,
                                 'previous_start', OLD.starts_at,
                                 'new_start', NEW.starts_at,
                                 'previous_end', OLD.ends_at,
                                 'new_end', NEW.ends_at,
                                 'db_user', CURRENT_USER
                             ),
                             CURRENT_TIMESTAMP
                         );
                     END IF;
                 END IF;

                 RETURN NEW;
             END;
             $$"
        );
    }
};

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
        // Se conserva la cita más antigua de cada choque y las demás pasan a `expired`.
        DB::statement(
            "UPDATE appointments a
             SET status = 'expired', updated_at = CURRENT_TIMESTAMP
             WHERE a.status IN ('pending','confirmed','checked_in')
               AND EXISTS (
                   SELECT 1
                   FROM appointments b
                   WHERE b.patient_id = a.patient_id
                     AND b.id < a.id
                     AND b.status IN ('pending','confirmed','checked_in')
                     AND tstzrange(b.starts_at, b.ends_at, '[)') && tstzrange(a.starts_at, a.ends_at, '[)')
               )"
        );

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
    }
};

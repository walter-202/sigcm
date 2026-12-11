<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agrega `registered_by_user_id` en `medical_consultations`, registra el
     * permiso Shield `RegisterOnBehalf:MedicalConsultation` y extiende los
     * procedimientos y trigger de firma clínica para auditar "Registrado por X a nombre de Y" (#25).
     */
    public function up(): void
    {
        if (Schema::hasTable('medical_consultations') && ! Schema::hasColumn('medical_consultations', 'registered_by_user_id')) {
            Schema::table('medical_consultations', function (Blueprint $table): void {
                $table->foreignId('registered_by_user_id')
                    ->nullable()
                    ->constrained('users')
                    ->restrictOnDelete();
            });
        }

        if (Schema::hasTable('permissions')) {
            $exists = DB::table('permissions')
                ->where('name', 'RegisterOnBehalf:MedicalConsultation')
                ->where('guard_name', 'web')
                ->exists();

            if (! $exists) {
                DB::table('permissions')->insert([
                    'name' => 'RegisterOnBehalf:MedicalConsultation',
                    'guard_name' => 'web',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION public.fn_auditoria_consultas()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $function$
DECLARE
    v_actor_user_id BIGINT;
    v_doctor_user_id BIGINT;
    v_doctor_name TEXT;
    v_actor_name TEXT;
    v_operation VARCHAR(12);
    v_payload JSONB;
BEGIN
    v_actor_user_id := NULLIF(current_setting('app.current_user_id', true), '')::BIGINT;

    SELECT d.user_id, btrim(d.first_names || ' ' || d.last_names)
    INTO v_doctor_user_id, v_doctor_name
    FROM doctors d
    WHERE d.id = NEW.doctor_id;

    IF v_actor_user_id IS NULL THEN
        v_actor_user_id := v_doctor_user_id;
    END IF;

    IF TG_OP = 'INSERT' THEN
        v_operation := CASE WHEN NEW.status = 'signed' THEN 'SIGN' ELSE 'INSERT' END;
        v_payload := jsonb_build_object(
            'new_status', NEW.status,
            'patient_id', NEW.patient_id,
            'doctor_id', NEW.doctor_id,
            'db_user', CURRENT_USER
        );

        IF v_operation = 'SIGN'
            AND v_actor_user_id IS NOT NULL
            AND (v_doctor_user_id IS NULL OR v_actor_user_id <> v_doctor_user_id) THEN
            SELECT u.name INTO v_actor_name
            FROM users u
            WHERE u.id = v_actor_user_id;

            IF v_actor_name IS NOT NULL AND v_doctor_name IS NOT NULL THEN
                v_payload := v_payload || jsonb_build_object(
                    'registered_by_user_id', v_actor_user_id,
                    'registered_by_name', v_actor_name,
                    'on_behalf_of_doctor', v_doctor_name
                );
            END IF;
        END IF;

        INSERT INTO audit_events (actor_user_id, entity_name, entity_id, operation, changed_fields, occurred_at)
        VALUES (
            v_actor_user_id,
            'medical_consultations',
            NEW.id,
            v_operation,
            v_payload,
            CURRENT_TIMESTAMP
        );
    ELSIF TG_OP = 'UPDATE' THEN
        IF OLD.status IS DISTINCT FROM NEW.status
           OR OLD.signed_at IS DISTINCT FROM NEW.signed_at
           OR OLD.chief_complaint IS DISTINCT FROM NEW.chief_complaint THEN
            v_operation := CASE
                WHEN OLD.status <> 'signed' AND NEW.status = 'signed' THEN 'SIGN'
                ELSE 'UPDATE'
            END;

            v_payload := jsonb_build_object(
                'previous_status', OLD.status,
                'new_status', NEW.status,
                'signed_at', NEW.signed_at,
                'db_user', CURRENT_USER
            );

            IF v_operation = 'SIGN'
                AND v_actor_user_id IS NOT NULL
                AND (v_doctor_user_id IS NULL OR v_actor_user_id <> v_doctor_user_id) THEN
                SELECT u.name INTO v_actor_name
                FROM users u
                WHERE u.id = v_actor_user_id;

                IF v_actor_name IS NOT NULL AND v_doctor_name IS NOT NULL THEN
                    v_payload := v_payload || jsonb_build_object(
                        'registered_by_user_id', v_actor_user_id,
                        'registered_by_name', v_actor_name,
                        'on_behalf_of_doctor', v_doctor_name
                    );
                END IF;
            END IF;

            INSERT INTO audit_events (actor_user_id, entity_name, entity_id, operation, changed_fields, occurred_at)
            VALUES (
                v_actor_user_id,
                'medical_consultations',
                NEW.id,
                v_operation,
                v_payload,
                CURRENT_TIMESTAMP
            );
        END IF;
    END IF;

    RETURN NEW;
END;
$function$;

CREATE OR REPLACE PROCEDURE public.sp_firmar_consulta_existente(
    IN p_consultation_id bigint,
    IN p_actor_user_id bigint DEFAULT NULL::bigint,
    IN p_care_episode_id bigint DEFAULT NULL::bigint,
    IN p_episode_title character varying DEFAULT 'Episodio clínico ambulatorio'::character varying
)
LANGUAGE plpgsql
AS $procedure$
DECLARE
    v_patient_id BIGINT;
    v_appointment_id BIGINT;
    v_status VARCHAR(15);
    v_chief_complaint TEXT;
    v_occurred_at TIMESTAMPTZ;
    v_signed_at TIMESTAMPTZ;
    v_clinical_record_id BIGINT;
    v_episode_id BIGINT;
    v_episode_record_id BIGINT;
    v_effective_title VARCHAR(180);
BEGIN
    IF p_actor_user_id IS NOT NULL THEN
        PERFORM set_config('app.current_user_id', p_actor_user_id::text, true);
    END IF;

    SELECT patient_id, appointment_id, status, chief_complaint, occurred_at
    INTO v_patient_id, v_appointment_id, v_status, v_chief_complaint, v_occurred_at
    FROM medical_consultations
    WHERE id = p_consultation_id
    FOR UPDATE;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'La consulta ID % no existe.', p_consultation_id;
    END IF;

    IF v_status = 'signed' THEN
        RAISE EXCEPTION 'La consulta ID % ya se encuentra firmada.', p_consultation_id;
    END IF;

    IF COALESCE(btrim(v_chief_complaint), '') = '' THEN
        RAISE EXCEPTION 'El motivo de consulta es obligatorio antes de firmar.';
    END IF;

    v_signed_at := clock_timestamp();
    IF v_signed_at < v_occurred_at THEN
        v_signed_at := v_occurred_at;
    END IF;

    UPDATE medical_consultations
    SET status = 'signed',
        signed_at = v_signed_at,
        registered_by_user_id = COALESCE(p_actor_user_id, registered_by_user_id),
        updated_at = v_signed_at
    WHERE id = p_consultation_id;

    SELECT id INTO v_clinical_record_id
    FROM clinical_records
    WHERE patient_id = v_patient_id
    FOR UPDATE;

    IF NOT FOUND THEN
        INSERT INTO clinical_records (
            patient_id,
            opened_from_consultation_id,
            opened_at,
            created_at,
            updated_at
        )
        VALUES (
            v_patient_id,
            p_consultation_id,
            v_signed_at,
            v_signed_at,
            v_signed_at
        )
        RETURNING id INTO v_clinical_record_id;
    END IF;

    IF p_care_episode_id IS NOT NULL THEN
        SELECT clinical_record_id INTO v_episode_record_id
        FROM care_episodes
        WHERE id = p_care_episode_id
        FOR UPDATE;

        IF NOT FOUND OR v_episode_record_id <> v_clinical_record_id THEN
            RAISE EXCEPTION 'El episodio ID % no pertenece a la historia clínica del paciente.', p_care_episode_id;
        END IF;

        INSERT INTO episode_consultations (
            episode_id,
            consultation_id,
            relation_type,
            created_at
        )
        VALUES (
            p_care_episode_id,
            p_consultation_id,
            'follow_up',
            v_signed_at
        );
    ELSE
        v_effective_title := COALESCE(NULLIF(btrim(COALESCE(p_episode_title, '')), ''), 'Episodio clínico ambulatorio');

        INSERT INTO care_episodes (
            clinical_record_id,
            opening_consultation_id,
            title,
            status,
            opened_at,
            created_at,
            updated_at
        )
        VALUES (
            v_clinical_record_id,
            p_consultation_id,
            v_effective_title,
            'active',
            v_signed_at,
            v_signed_at,
            v_signed_at
        )
        RETURNING id INTO v_episode_id;

        INSERT INTO episode_consultations (
            episode_id,
            consultation_id,
            relation_type,
            created_at
        )
        VALUES (
            v_episode_id,
            p_consultation_id,
            'initial',
            v_signed_at
        );
    END IF;

    IF v_appointment_id IS NOT NULL THEN
        UPDATE appointments
        SET status = 'completed',
            updated_at = v_signed_at
        WHERE id = v_appointment_id;

        UPDATE follow_up_plans
        SET status = 'completed',
            resulting_consultation_id = p_consultation_id,
            updated_at = v_signed_at
        WHERE appointment_id = v_appointment_id
          AND status IN ('pending', 'scheduled');
    END IF;

EXCEPTION
    WHEN OTHERS THEN
        RAISE EXCEPTION 'Error crítico: firma de consulta revertida. Detalle: %', SQLERRM;
END;
$procedure$;

CREATE OR REPLACE PROCEDURE public.sp_registrar_y_firmar_consulta_segura(
    IN p_patient_id bigint,
    IN p_doctor_id bigint,
    IN p_appointment_id bigint,
    IN p_chief_complaint text,
    IN p_subjective text,
    IN p_objective text,
    IN p_assessment text,
    IN p_plan text,
    IN p_episode_title character varying,
    IN p_actor_user_id bigint DEFAULT NULL::bigint,
    IN p_care_episode_id bigint DEFAULT NULL::bigint
)
LANGUAGE plpgsql
AS $procedure$
DECLARE
    v_patient_id BIGINT;
    v_doctor_id BIGINT;
    v_appt_patient_id BIGINT;
    v_appt_doctor_id BIGINT;
    v_appt_status VARCHAR(20);
    v_occurred_at TIMESTAMPTZ;
    v_signed_at TIMESTAMPTZ;
    v_consultation_id BIGINT;
    v_clinical_record_id BIGINT;
    v_episode_id BIGINT;
    v_episode_record_id BIGINT;
    v_effective_title VARCHAR(180);
BEGIN
    IF p_actor_user_id IS NOT NULL THEN
        PERFORM set_config('app.current_user_id', p_actor_user_id::text, true);
    END IF;

    IF COALESCE(btrim(p_chief_complaint), '') = '' THEN
        RAISE EXCEPTION 'El motivo de consulta es obligatorio para firmar.';
    END IF;

    SELECT id INTO v_patient_id
    FROM patients
    WHERE id = p_patient_id AND is_active = TRUE
    FOR UPDATE;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'El paciente ID % no existe o está inactivo.', p_patient_id;
    END IF;

    SELECT id INTO v_doctor_id
    FROM doctors
    WHERE id = p_doctor_id AND is_active = TRUE;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'El médico ID % no existe o está inactivo.', p_doctor_id;
    END IF;

    IF p_appointment_id IS NOT NULL THEN
        SELECT patient_id, doctor_id, status
        INTO v_appt_patient_id, v_appt_doctor_id, v_appt_status
        FROM appointments
        WHERE id = p_appointment_id
        FOR UPDATE;

        IF NOT FOUND THEN
            RAISE EXCEPTION 'La cita ID % no existe.', p_appointment_id;
        END IF;

        IF v_appt_patient_id <> p_patient_id OR v_appt_doctor_id <> p_doctor_id THEN
            RAISE EXCEPTION 'La cita ID % no corresponde al paciente y médico seleccionados.', p_appointment_id;
        END IF;

        IF v_appt_status IN ('completed', 'cancelled', 'no_show') THEN
            RAISE EXCEPTION 'No se puede registrar una consulta sobre una cita en estado %.', v_appt_status;
        END IF;

        IF EXISTS (SELECT 1 FROM medical_consultations WHERE appointment_id = p_appointment_id) THEN
            RAISE EXCEPTION 'La cita ID % ya posee una consulta médica asociada.', p_appointment_id;
        END IF;
    END IF;

    v_occurred_at := clock_timestamp();

    INSERT INTO medical_consultations (
        patient_id,
        doctor_id,
        appointment_id,
        registered_by_user_id,
        occurred_at,
        status,
        chief_complaint,
        subjective,
        objective,
        assessment,
        plan,
        created_at,
        updated_at
    )
    VALUES (
        p_patient_id,
        p_doctor_id,
        p_appointment_id,
        p_actor_user_id,
        v_occurred_at,
        'draft',
        btrim(p_chief_complaint),
        NULLIF(btrim(COALESCE(p_subjective, '')), ''),
        NULLIF(btrim(COALESCE(p_objective, '')), ''),
        NULLIF(btrim(COALESCE(p_assessment, '')), ''),
        NULLIF(btrim(COALESCE(p_plan, '')), ''),
        v_occurred_at,
        v_occurred_at
    )
    RETURNING id INTO v_consultation_id;

    v_signed_at := clock_timestamp();
    IF v_signed_at < v_occurred_at THEN
        v_signed_at := v_occurred_at;
    END IF;

    UPDATE medical_consultations
    SET status = 'signed',
        signed_at = v_signed_at,
        updated_at = v_signed_at
    WHERE id = v_consultation_id;

    SELECT id INTO v_clinical_record_id
    FROM clinical_records
    WHERE patient_id = p_patient_id
    FOR UPDATE;

    IF NOT FOUND THEN
        INSERT INTO clinical_records (
            patient_id,
            opened_from_consultation_id,
            opened_at,
            created_at,
            updated_at
        )
        VALUES (
            p_patient_id,
            v_consultation_id,
            v_signed_at,
            v_signed_at,
            v_signed_at
        )
        RETURNING id INTO v_clinical_record_id;
    END IF;

    IF p_care_episode_id IS NOT NULL THEN
        SELECT clinical_record_id INTO v_episode_record_id
        FROM care_episodes
        WHERE id = p_care_episode_id
        FOR UPDATE;

        IF NOT FOUND OR v_episode_record_id <> v_clinical_record_id THEN
            RAISE EXCEPTION 'El episodio ID % no existe o no pertenece a la historia clínica del paciente.', p_care_episode_id;
        END IF;

        INSERT INTO episode_consultations (
            episode_id,
            consultation_id,
            relation_type,
            created_at
        )
        VALUES (
            p_care_episode_id,
            v_consultation_id,
            'follow_up',
            v_signed_at
        );
    ELSE
        v_effective_title := COALESCE(NULLIF(btrim(COALESCE(p_episode_title, '')), ''), 'Episodio clínico ambulatorio');

        INSERT INTO care_episodes (
            clinical_record_id,
            opening_consultation_id,
            title,
            status,
            opened_at,
            created_at,
            updated_at
        )
        VALUES (
            v_clinical_record_id,
            v_consultation_id,
            v_effective_title,
            'active',
            v_signed_at,
            v_signed_at,
            v_signed_at
        )
        RETURNING id INTO v_episode_id;

        INSERT INTO episode_consultations (
            episode_id,
            consultation_id,
            relation_type,
            created_at
        )
        VALUES (
            v_episode_id,
            v_consultation_id,
            'initial',
            v_signed_at
        );
    END IF;

    IF p_appointment_id IS NOT NULL THEN
        UPDATE appointments
        SET status = 'completed',
            updated_at = v_signed_at
        WHERE id = p_appointment_id;

        UPDATE follow_up_plans
        SET status = 'completed',
            resulting_consultation_id = v_consultation_id,
            updated_at = v_signed_at
        WHERE appointment_id = p_appointment_id
          AND status IN ('pending', 'scheduled');
    END IF;

    RAISE NOTICE 'Consulta ID % firmada e historia clínica ID % actualizada.',
        v_consultation_id, v_clinical_record_id;

EXCEPTION
    WHEN OTHERS THEN
        RAISE EXCEPTION 'Error crítico: transacción clínica revertida. Detalle: %', SQLERRM;
END;
$procedure$;
SQL);
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION public.fn_auditoria_consultas()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $function$
DECLARE
    v_actor_user_id BIGINT;
    v_operation VARCHAR(12);
BEGIN
    v_actor_user_id := NULLIF(current_setting('app.current_user_id', true), '')::BIGINT;

    IF v_actor_user_id IS NULL THEN
        SELECT d.user_id
        INTO v_actor_user_id
        FROM doctors d
        WHERE d.id = NEW.doctor_id;
    END IF;

    IF TG_OP = 'INSERT' THEN
        v_operation := CASE WHEN NEW.status = 'signed' THEN 'SIGN' ELSE 'INSERT' END;
        INSERT INTO audit_events (actor_user_id, entity_name, entity_id, operation, changed_fields, occurred_at)
        VALUES (
            v_actor_user_id,
            'medical_consultations',
            NEW.id,
            v_operation,
            jsonb_build_object(
                'new_status', NEW.status,
                'patient_id', NEW.patient_id,
                'doctor_id', NEW.doctor_id,
                'db_user', CURRENT_USER
            ),
            CURRENT_TIMESTAMP
        );
    ELSIF TG_OP = 'UPDATE' THEN
        IF OLD.status IS DISTINCT FROM NEW.status
           OR OLD.signed_at IS DISTINCT FROM NEW.signed_at
           OR OLD.chief_complaint IS DISTINCT FROM NEW.chief_complaint THEN
            v_operation := CASE
                WHEN OLD.status <> 'signed' AND NEW.status = 'signed' THEN 'SIGN'
                ELSE 'UPDATE'
            END;

            INSERT INTO audit_events (actor_user_id, entity_name, entity_id, operation, changed_fields, occurred_at)
            VALUES (
                v_actor_user_id,
                'medical_consultations',
                NEW.id,
                v_operation,
                jsonb_build_object(
                    'previous_status', OLD.status,
                    'new_status', NEW.status,
                    'signed_at', NEW.signed_at,
                    'db_user', CURRENT_USER
                ),
                CURRENT_TIMESTAMP
            );
        END IF;
    END IF;

    RETURN NEW;
END;
$function$;

CREATE OR REPLACE PROCEDURE public.sp_firmar_consulta_existente(
    IN p_consultation_id bigint,
    IN p_actor_user_id bigint DEFAULT NULL::bigint,
    IN p_care_episode_id bigint DEFAULT NULL::bigint,
    IN p_episode_title character varying DEFAULT 'Episodio clínico ambulatorio'::character varying
)
LANGUAGE plpgsql
AS $procedure$
DECLARE
    v_patient_id BIGINT;
    v_appointment_id BIGINT;
    v_status VARCHAR(15);
    v_chief_complaint TEXT;
    v_occurred_at TIMESTAMPTZ;
    v_signed_at TIMESTAMPTZ;
    v_clinical_record_id BIGINT;
    v_episode_id BIGINT;
    v_episode_record_id BIGINT;
    v_effective_title VARCHAR(180);
BEGIN
    IF p_actor_user_id IS NOT NULL THEN
        PERFORM set_config('app.current_user_id', p_actor_user_id::text, true);
    END IF;

    SELECT patient_id, appointment_id, status, chief_complaint, occurred_at
    INTO v_patient_id, v_appointment_id, v_status, v_chief_complaint, v_occurred_at
    FROM medical_consultations
    WHERE id = p_consultation_id
    FOR UPDATE;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'La consulta ID % no existe.', p_consultation_id;
    END IF;

    IF v_status = 'signed' THEN
        RAISE EXCEPTION 'La consulta ID % ya se encuentra firmada.', p_consultation_id;
    END IF;

    IF COALESCE(btrim(v_chief_complaint), '') = '' THEN
        RAISE EXCEPTION 'El motivo de consulta es obligatorio antes de firmar.';
    END IF;

    v_signed_at := clock_timestamp();
    IF v_signed_at < v_occurred_at THEN
        v_signed_at := v_occurred_at;
    END IF;

    UPDATE medical_consultations
    SET status = 'signed',
        signed_at = v_signed_at,
        updated_at = v_signed_at
    WHERE id = p_consultation_id;

    SELECT id INTO v_clinical_record_id
    FROM clinical_records
    WHERE patient_id = v_patient_id
    FOR UPDATE;

    IF NOT FOUND THEN
        INSERT INTO clinical_records (
            patient_id,
            opened_from_consultation_id,
            opened_at,
            created_at,
            updated_at
        )
        VALUES (
            v_patient_id,
            p_consultation_id,
            v_signed_at,
            v_signed_at,
            v_signed_at
        )
        RETURNING id INTO v_clinical_record_id;
    END IF;

    IF p_care_episode_id IS NOT NULL THEN
        SELECT clinical_record_id INTO v_episode_record_id
        FROM care_episodes
        WHERE id = p_care_episode_id
        FOR UPDATE;

        IF NOT FOUND OR v_episode_record_id <> v_clinical_record_id THEN
            RAISE EXCEPTION 'El episodio ID % no pertenece a la historia clínica del paciente.', p_care_episode_id;
        END IF;

        INSERT INTO episode_consultations (
            episode_id,
            consultation_id,
            relation_type,
            created_at
        )
        VALUES (
            p_care_episode_id,
            p_consultation_id,
            'follow_up',
            v_signed_at
        );
    ELSE
        v_effective_title := COALESCE(NULLIF(btrim(COALESCE(p_episode_title, '')), ''), 'Episodio clínico ambulatorio');

        INSERT INTO care_episodes (
            clinical_record_id,
            opening_consultation_id,
            title,
            status,
            opened_at,
            created_at,
            updated_at
        )
        VALUES (
            v_clinical_record_id,
            p_consultation_id,
            v_effective_title,
            'active',
            v_signed_at,
            v_signed_at,
            v_signed_at
        )
        RETURNING id INTO v_episode_id;

        INSERT INTO episode_consultations (
            episode_id,
            consultation_id,
            relation_type,
            created_at
        )
        VALUES (
            v_episode_id,
            p_consultation_id,
            'initial',
            v_signed_at
        );
    END IF;

    IF v_appointment_id IS NOT NULL THEN
        UPDATE appointments
        SET status = 'completed',
            updated_at = v_signed_at
        WHERE id = v_appointment_id;

        UPDATE follow_up_plans
        SET status = 'completed',
            resulting_consultation_id = p_consultation_id,
            updated_at = v_signed_at
        WHERE appointment_id = v_appointment_id
          AND status IN ('pending', 'scheduled');
    END IF;

EXCEPTION
    WHEN OTHERS THEN
        RAISE EXCEPTION 'Error crítico: firma de consulta revertida. Detalle: %', SQLERRM;
END;
$procedure$;

CREATE OR REPLACE PROCEDURE public.sp_registrar_y_firmar_consulta_segura(
    IN p_patient_id bigint,
    IN p_doctor_id bigint,
    IN p_appointment_id bigint,
    IN p_chief_complaint text,
    IN p_subjective text,
    IN p_objective text,
    IN p_assessment text,
    IN p_plan text,
    IN p_episode_title character varying,
    IN p_actor_user_id bigint DEFAULT NULL::bigint,
    IN p_care_episode_id bigint DEFAULT NULL::bigint
)
LANGUAGE plpgsql
AS $procedure$
DECLARE
    v_patient_id BIGINT;
    v_doctor_id BIGINT;
    v_appt_patient_id BIGINT;
    v_appt_doctor_id BIGINT;
    v_appt_status VARCHAR(20);
    v_occurred_at TIMESTAMPTZ;
    v_signed_at TIMESTAMPTZ;
    v_consultation_id BIGINT;
    v_clinical_record_id BIGINT;
    v_episode_id BIGINT;
    v_episode_record_id BIGINT;
    v_effective_title VARCHAR(180);
BEGIN
    IF p_actor_user_id IS NOT NULL THEN
        PERFORM set_config('app.current_user_id', p_actor_user_id::text, true);
    END IF;

    IF COALESCE(btrim(p_chief_complaint), '') = '' THEN
        RAISE EXCEPTION 'El motivo de consulta es obligatorio para firmar.';
    END IF;

    SELECT id INTO v_patient_id
    FROM patients
    WHERE id = p_patient_id AND is_active = TRUE
    FOR UPDATE;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'El paciente ID % no existe o está inactivo.', p_patient_id;
    END IF;

    SELECT id INTO v_doctor_id
    FROM doctors
    WHERE id = p_doctor_id AND is_active = TRUE;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'El médico ID % no existe o está inactivo.', p_doctor_id;
    END IF;

    IF p_appointment_id IS NOT NULL THEN
        SELECT patient_id, doctor_id, status
        INTO v_appt_patient_id, v_appt_doctor_id, v_appt_status
        FROM appointments
        WHERE id = p_appointment_id
        FOR UPDATE;

        IF NOT FOUND THEN
            RAISE EXCEPTION 'La cita ID % no existe.', p_appointment_id;
        END IF;

        IF v_appt_patient_id <> p_patient_id OR v_appt_doctor_id <> p_doctor_id THEN
            RAISE EXCEPTION 'La cita ID % no corresponde al paciente y médico seleccionados.', p_appointment_id;
        END IF;

        IF v_appt_status IN ('completed', 'cancelled', 'no_show') THEN
            RAISE EXCEPTION 'No se puede registrar una consulta sobre una cita en estado %.', v_appt_status;
        END IF;

        IF EXISTS (SELECT 1 FROM medical_consultations WHERE appointment_id = p_appointment_id) THEN
            RAISE EXCEPTION 'La cita ID % ya posee una consulta médica asociada.', p_appointment_id;
        END IF;
    END IF;

    v_occurred_at := clock_timestamp();

    INSERT INTO medical_consultations (
        patient_id,
        doctor_id,
        appointment_id,
        occurred_at,
        status,
        chief_complaint,
        subjective,
        objective,
        assessment,
        plan,
        created_at,
        updated_at
    )
    VALUES (
        p_patient_id,
        p_doctor_id,
        p_appointment_id,
        v_occurred_at,
        'draft',
        btrim(p_chief_complaint),
        NULLIF(btrim(COALESCE(p_subjective, '')), ''),
        NULLIF(btrim(COALESCE(p_objective, '')), ''),
        NULLIF(btrim(COALESCE(p_assessment, '')), ''),
        NULLIF(btrim(COALESCE(p_plan, '')), ''),
        v_occurred_at,
        v_occurred_at
    )
    RETURNING id INTO v_consultation_id;

    v_signed_at := clock_timestamp();
    IF v_signed_at < v_occurred_at THEN
        v_signed_at := v_occurred_at;
    END IF;

    UPDATE medical_consultations
    SET status = 'signed',
        signed_at = v_signed_at,
        updated_at = v_signed_at
    WHERE id = v_consultation_id;

    SELECT id INTO v_clinical_record_id
    FROM clinical_records
    WHERE patient_id = p_patient_id
    FOR UPDATE;

    IF NOT FOUND THEN
        INSERT INTO clinical_records (
            patient_id,
            opened_from_consultation_id,
            opened_at,
            created_at,
            updated_at
        )
        VALUES (
            p_patient_id,
            v_consultation_id,
            v_signed_at,
            v_signed_at,
            v_signed_at
        )
        RETURNING id INTO v_clinical_record_id;
    END IF;

    IF p_care_episode_id IS NOT NULL THEN
        SELECT clinical_record_id INTO v_episode_record_id
        FROM care_episodes
        WHERE id = p_care_episode_id
        FOR UPDATE;

        IF NOT FOUND OR v_episode_record_id <> v_clinical_record_id THEN
            RAISE EXCEPTION 'El episodio ID % no existe o no pertenece a la historia clínica del paciente.', p_care_episode_id;
        END IF;

        INSERT INTO episode_consultations (
            episode_id,
            consultation_id,
            relation_type,
            created_at
        )
        VALUES (
            p_care_episode_id,
            v_consultation_id,
            'follow_up',
            v_signed_at
        );
    ELSE
        v_effective_title := COALESCE(NULLIF(btrim(COALESCE(p_episode_title, '')), ''), 'Episodio clínico ambulatorio');

        INSERT INTO care_episodes (
            clinical_record_id,
            opening_consultation_id,
            title,
            status,
            opened_at,
            created_at,
            updated_at
        )
        VALUES (
            v_clinical_record_id,
            v_consultation_id,
            v_effective_title,
            'active',
            v_signed_at,
            v_signed_at,
            v_signed_at
        )
        RETURNING id INTO v_episode_id;

        INSERT INTO episode_consultations (
            episode_id,
            consultation_id,
            relation_type,
            created_at
        )
        VALUES (
            v_episode_id,
            v_consultation_id,
            'initial',
            v_signed_at
        );
    END IF;

    IF p_appointment_id IS NOT NULL THEN
        UPDATE appointments
        SET status = 'completed',
            updated_at = v_signed_at
        WHERE id = p_appointment_id;

        UPDATE follow_up_plans
        SET status = 'completed',
            resulting_consultation_id = v_consultation_id,
            updated_at = v_signed_at
        WHERE appointment_id = p_appointment_id
          AND status IN ('pending', 'scheduled');
    END IF;

    RAISE NOTICE 'Consulta ID % firmada e historia clínica ID % actualizada.',
        v_consultation_id, v_clinical_record_id;

EXCEPTION
    WHEN OTHERS THEN
        RAISE EXCEPTION 'Error crítico: transacción clínica revertida. Detalle: %', SQLERRM;
END;
$procedure$;
SQL);
        }

        if (Schema::hasTable('medical_consultations') && Schema::hasColumn('medical_consultations', 'registered_by_user_id')) {
            Schema::table('medical_consultations', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('registered_by_user_id');
            });
        }
    }
};

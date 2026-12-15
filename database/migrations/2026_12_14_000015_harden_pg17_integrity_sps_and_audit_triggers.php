<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Endurecimiento PG17 (#111 Bloque 3):
     * - Normaliza `document_type = 'PAS'` histórico a `'PASAPORTE'`.
     * - Impide operar sobre citas `'expired'` en SPs y preserva `SQLSTATE`.
     * - Agrega FKs `RESTRICT` en precios de servicio, caja, secuencias y pagos.
     * - Extiende triggers de auditoría hacia `audit_events` para sedes, servicios, cobros y caja.
     */
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        // 1) Normaliza paciente #7 (y cualquier registro histórico con 'PAS') al valor canónico.
        DB::unprepared(<<<'SQL'
UPDATE patients
SET document_type = 'PASAPORTE',
    updated_at = CURRENT_TIMESTAMP
WHERE document_type = 'PAS';
SQL);

        // 2) Procedimientos almacenados actualizados: rechazan 'expired' y preservan SQLSTATE.
        DB::unprepared(<<<'SQL'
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
    v_sqlstate TEXT;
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
        v_sqlstate := SQLSTATE;
        RAISE EXCEPTION 'Error crítico: firma de consulta revertida. Detalle: %', SQLERRM
            USING ERRCODE = v_sqlstate;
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
    v_sqlstate TEXT;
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

        IF v_appt_status IN ('completed', 'cancelled', 'no_show', 'expired') THEN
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
        v_sqlstate := SQLSTATE;
        RAISE EXCEPTION 'Error crítico: transacción clínica revertida. Detalle: %', SQLERRM
            USING ERRCODE = v_sqlstate;
END;
$procedure$;

CREATE OR REPLACE PROCEDURE public.sp_sustituir_receta_segura(
    IN p_old_prescription_id BIGINT,
    IN p_actor_user_id BIGINT,
    IN p_notes TEXT,
    OUT p_new_prescription_id BIGINT
)
LANGUAGE plpgsql
AS $$
DECLARE
    v_consultation_id BIGINT;
    v_old_status VARCHAR(20);
    v_sqlstate TEXT;
BEGIN
    IF p_actor_user_id IS NOT NULL THEN
        PERFORM set_config('app.current_user_id', p_actor_user_id::text, true);
    END IF;

    SELECT consultation_id, status
    INTO v_consultation_id, v_old_status
    FROM prescriptions
    WHERE id = p_old_prescription_id
    FOR UPDATE;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'La receta ID % no existe.', p_old_prescription_id;
    END IF;

    IF v_old_status <> 'issued' THEN
        RAISE EXCEPTION 'Solo se puede sustituir una receta en estado issued (actual: %).', v_old_status;
    END IF;

    UPDATE prescriptions
    SET status = 'replaced'
    WHERE id = p_old_prescription_id;

    INSERT INTO prescriptions (
        consultation_id,
        supersedes_prescription_id,
        status,
        issued_at,
        notes,
        created_at
    )
    VALUES (
        v_consultation_id,
        p_old_prescription_id,
        'draft',
        NULL,
        NULLIF(btrim(COALESCE(p_notes, '')), ''),
        clock_timestamp()
    )
    RETURNING id INTO p_new_prescription_id;

EXCEPTION
    WHEN OTHERS THEN
        v_sqlstate := SQLSTATE;
        RAISE EXCEPTION 'Error crítico: sustitución de receta revertida. Detalle: %', SQLERRM
            USING ERRCODE = v_sqlstate;
END;
$$;

CREATE OR REPLACE PROCEDURE public.sp_reprogramar_cita_segura(
    IN p_appointment_id BIGINT,
    IN p_changed_by_user_id BIGINT,
    IN p_new_start TIMESTAMPTZ,
    IN p_new_end TIMESTAMPTZ,
    IN p_reason TEXT
)
LANGUAGE plpgsql
AS $$
DECLARE
    v_prev_start TIMESTAMPTZ;
    v_prev_end TIMESTAMPTZ;
    v_status VARCHAR(20);
    v_sqlstate TEXT;
BEGIN
    IF p_changed_by_user_id IS NOT NULL THEN
        PERFORM set_config('app.current_user_id', p_changed_by_user_id::text, true);
    END IF;

    IF p_new_end <= p_new_start THEN
        RAISE EXCEPTION 'La fecha de fin debe ser posterior a la fecha de inicio.';
    END IF;

    IF COALESCE(btrim(p_reason), '') = '' THEN
        RAISE EXCEPTION 'El motivo de reprogramación es obligatorio.';
    END IF;

    SELECT starts_at, ends_at, status
    INTO v_prev_start, v_prev_end, v_status
    FROM appointments
    WHERE id = p_appointment_id
    FOR UPDATE;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'La cita ID % no existe.', p_appointment_id;
    END IF;

    IF v_status IN ('completed', 'cancelled', 'no_show', 'expired') THEN
        RAISE EXCEPTION 'No se puede reprogramar una cita en estado %.', v_status;
    END IF;

    IF v_prev_start = p_new_start AND v_prev_end = p_new_end THEN
        RAISE EXCEPTION 'El nuevo horario debe ser distinto al horario anterior.';
    END IF;

    INSERT INTO appointment_reschedules (
        appointment_id,
        changed_by_user_id,
        previous_start,
        previous_end,
        new_start,
        new_end,
        reason,
        created_at
    )
    VALUES (
        p_appointment_id,
        p_changed_by_user_id,
        v_prev_start,
        v_prev_end,
        p_new_start,
        p_new_end,
        btrim(p_reason),
        clock_timestamp()
    );

    UPDATE appointments
    SET starts_at = p_new_start,
        ends_at = p_new_end,
        updated_at = clock_timestamp()
    WHERE id = p_appointment_id;

    RAISE NOTICE 'Cita ID % reprogramada con éxito.', p_appointment_id;

EXCEPTION
    WHEN OTHERS THEN
        v_sqlstate := SQLSTATE;
        RAISE EXCEPTION 'Error crítico: reprogramación revertida. Detalle: %', SQLERRM
            USING ERRCODE = v_sqlstate;
END;
$$;
SQL);

        // 3) Claves foráneas RESTRICT en tablas multi-sede, caja, secuencias y cobros.
        DB::unprepared(<<<'SQL'
DO $$
BEGIN
    IF to_regclass('public.service_prices') IS NOT NULL
       AND to_regclass('public.sites') IS NOT NULL
       AND NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_service_prices_site_id') THEN
        ALTER TABLE service_prices
            ADD CONSTRAINT fk_service_prices_site_id
            FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE RESTRICT;
    END IF;

    IF to_regclass('public.cash_sessions') IS NOT NULL
       AND to_regclass('public.sites') IS NOT NULL
       AND NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_cash_sessions_site_id') THEN
        ALTER TABLE cash_sessions
            ADD CONSTRAINT fk_cash_sessions_site_id
            FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE RESTRICT;
    END IF;

    IF to_regclass('public.receipt_sequences') IS NOT NULL
       AND to_regclass('public.sites') IS NOT NULL
       AND NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_receipt_sequences_site_id') THEN
        ALTER TABLE receipt_sequences
            ADD CONSTRAINT fk_receipt_sequences_site_id
            FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE RESTRICT;
    END IF;

    IF to_regclass('public.cobros_payments') IS NOT NULL
       AND to_regclass('public.users') IS NOT NULL THEN
        IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_cobros_payments_registered_by') THEN
            ALTER TABLE cobros_payments
                ADD CONSTRAINT fk_cobros_payments_registered_by
                FOREIGN KEY (registered_by) REFERENCES users(id) ON DELETE RESTRICT;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_cobros_payments_verified_by') THEN
            ALTER TABLE cobros_payments
                ADD CONSTRAINT fk_cobros_payments_verified_by
                FOREIGN KEY (verified_by) REFERENCES users(id) ON DELETE RESTRICT;
        END IF;
    END IF;

    IF to_regclass('public.cobros_charges') IS NOT NULL
       AND EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'cobros_charges_created_by_foreign') THEN
        ALTER TABLE cobros_charges DROP CONSTRAINT cobros_charges_created_by_foreign;
        ALTER TABLE cobros_charges
            ADD CONSTRAINT cobros_charges_created_by_foreign
            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT;
    END IF;

    IF to_regclass('public.cash_sessions') IS NOT NULL
       AND EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'cash_sessions_closed_by_foreign') THEN
        ALTER TABLE cash_sessions DROP CONSTRAINT cash_sessions_closed_by_foreign;
        ALTER TABLE cash_sessions
            ADD CONSTRAINT cash_sessions_closed_by_foreign
            FOREIGN KEY (closed_by) REFERENCES users(id) ON DELETE RESTRICT;
    END IF;
END
$$;
SQL);

        // 4) Auditoría extendida hacia audit_events para sedes, servicios, cobros y caja.
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION fn_auditoria_columnas_permitidas(p_tabla TEXT)
RETURNS TEXT[]
LANGUAGE sql
STABLE
AS $$
    SELECT CASE p_tabla
        WHEN 'patient_medications' THEN ARRAY['patient_id', 'status', 'source']
        WHEN 'clinical_orders' THEN ARRAY['consultation_id', 'order_type', 'status', 'priority']
        WHEN 'referrals' THEN ARRAY['consultation_id', 'status']
        WHEN 'follow_up_plans' THEN ARRAY['originating_consultation_id', 'episode_id', 'appointment_id', 'status']
        WHEN 'care_plans' THEN ARRAY['episode_id', 'status']
        WHEN 'care_plan_activities' THEN ARRAY['care_plan_id', 'status']
        WHEN 'clinical_observations' THEN ARRAY['consultation_id', 'code', 'unit_code']
        WHEN 'consultation_diagnoses' THEN ARRAY['consultation_id', 'patient_condition_id', 'certainty', 'is_primary']
        WHEN 'users' THEN ARRAY['name', 'email', 'is_active', 'email_verified_at']
        WHEN 'doctors' THEN ARRAY['user_id', 'professional_license', 'is_active']
        WHEN 'roles' THEN ARRAY['name']
        WHEN 'role_has_permissions' THEN ARRAY['role_id', 'permission_id']
        WHEN 'model_has_roles' THEN ARRAY['role_id', 'model_type', 'model_id']
        WHEN 'model_has_permissions' THEN ARRAY['permission_id', 'model_type', 'model_id']
        WHEN 'sites' THEN ARRAY['name', 'code', 'timezone', 'is_active']
        WHEN 'services' THEN ARRAY['name', 'specialty', 'duration_minutes', 'is_active']
        WHEN 'service_prices' THEN ARRAY['service_id', 'site_id', 'price', 'currency', 'valid_from', 'valid_to']
        WHEN 'cash_sessions' THEN ARRAY['user_id', 'site_id', 'status', 'opening_cents', 'counted_cash_cents', 'difference_cents', 'closed_by']
        WHEN 'cobros_charges' THEN ARRAY['site_id', 'appointment_id', 'service_id', 'status', 'amount_cents', 'paid_amount_cents', 'refund_pending_cents']
        WHEN 'cobros_payments' THEN ARRAY['charge_id', 'site_id', 'cash_session_id', 'status', 'method', 'amount_cents', 'receipt_number', 'registered_by', 'verified_by']
        ELSE ARRAY[]::TEXT[]
    END;
$$;

DO $$
DECLARE
    v_tabla TEXT;
BEGIN
    FOREACH v_tabla IN ARRAY ARRAY[
        'sites',
        'services',
        'service_prices',
        'cash_sessions',
        'cobros_charges',
        'cobros_payments'
    ]
    LOOP
        IF to_regclass('public.' || v_tabla) IS NOT NULL THEN
            EXECUTE format('DROP TRIGGER IF EXISTS %I ON %I', 'trg_auditoria_' || v_tabla, v_tabla);
            EXECUTE format(
                'CREATE TRIGGER %I AFTER INSERT OR UPDATE OR DELETE ON %I FOR EACH ROW EXECUTE FUNCTION fn_auditoria_registro_generico()',
                'trg_auditoria_' || v_tabla,
                v_tabla
            );
        END IF;
    END LOOP;
END
$$;
SQL);
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
DO $$
DECLARE
    v_tabla TEXT;
BEGIN
    FOREACH v_tabla IN ARRAY ARRAY[
        'sites',
        'services',
        'service_prices',
        'cash_sessions',
        'cobros_charges',
        'cobros_payments'
    ]
    LOOP
        IF to_regclass('public.' || v_tabla) IS NOT NULL THEN
            EXECUTE format('DROP TRIGGER IF EXISTS %I ON %I', 'trg_auditoria_' || v_tabla, v_tabla);
        END IF;
    END LOOP;
END
$$;

CREATE OR REPLACE FUNCTION fn_auditoria_columnas_permitidas(p_tabla TEXT)
RETURNS TEXT[]
LANGUAGE sql
STABLE
AS $$
    SELECT CASE p_tabla
        WHEN 'patient_medications' THEN ARRAY['patient_id', 'status', 'source']
        WHEN 'clinical_orders' THEN ARRAY['consultation_id', 'order_type', 'status', 'priority']
        WHEN 'referrals' THEN ARRAY['consultation_id', 'status']
        WHEN 'follow_up_plans' THEN ARRAY['originating_consultation_id', 'episode_id', 'appointment_id', 'status']
        WHEN 'care_plans' THEN ARRAY['episode_id', 'status']
        WHEN 'care_plan_activities' THEN ARRAY['care_plan_id', 'status']
        WHEN 'clinical_observations' THEN ARRAY['consultation_id', 'code', 'unit_code']
        WHEN 'consultation_diagnoses' THEN ARRAY['consultation_id', 'patient_condition_id', 'certainty', 'is_primary']
        WHEN 'users' THEN ARRAY['name', 'email', 'is_active', 'email_verified_at']
        WHEN 'doctors' THEN ARRAY['user_id', 'professional_license', 'is_active']
        WHEN 'roles' THEN ARRAY['name']
        WHEN 'role_has_permissions' THEN ARRAY['role_id', 'permission_id']
        WHEN 'model_has_roles' THEN ARRAY['role_id', 'model_type', 'model_id']
        WHEN 'model_has_permissions' THEN ARRAY['permission_id', 'model_type', 'model_id']
        ELSE ARRAY[]::TEXT[]
    END;
$$;

ALTER TABLE IF EXISTS service_prices DROP CONSTRAINT IF EXISTS fk_service_prices_site_id;
ALTER TABLE IF EXISTS cash_sessions DROP CONSTRAINT IF EXISTS fk_cash_sessions_site_id;
ALTER TABLE IF EXISTS receipt_sequences DROP CONSTRAINT IF EXISTS fk_receipt_sequences_site_id;
ALTER TABLE IF EXISTS cobros_payments DROP CONSTRAINT IF EXISTS fk_cobros_payments_registered_by;
ALTER TABLE IF EXISTS cobros_payments DROP CONSTRAINT IF EXISTS fk_cobros_payments_verified_by;

DO $$
BEGIN
    IF to_regclass('public.cobros_charges') IS NOT NULL
       AND EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'cobros_charges_created_by_foreign') THEN
        ALTER TABLE cobros_charges DROP CONSTRAINT cobros_charges_created_by_foreign;
        ALTER TABLE cobros_charges
            ADD CONSTRAINT cobros_charges_created_by_foreign
            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL;
    END IF;

    IF to_regclass('public.cash_sessions') IS NOT NULL
       AND EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'cash_sessions_closed_by_foreign') THEN
        ALTER TABLE cash_sessions DROP CONSTRAINT cash_sessions_closed_by_foreign;
        ALTER TABLE cash_sessions
            ADD CONSTRAINT cash_sessions_closed_by_foreign
            FOREIGN KEY (closed_by) REFERENCES users(id) ON DELETE SET NULL;
    END IF;
END
$$;
SQL);
    }
};

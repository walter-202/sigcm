<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Identificador del CHECK de tipo de documento en `patients`.
     */
    private const string DOCUMENT_TYPE_CONSTRAINT = 'ck_patient_document_type_ci_pasaporte';

    /**
     * Identificador del CHECK de longitud de documento.
     */
    private const string DOCUMENT_NUMBER_CONSTRAINT = 'ck_patient_document_number_by_type';

    /**
     * Identificador del CHECK de celular.
     */
    private const string PHONE_CONSTRAINT = 'ck_patient_phone_format';

    /**
     * Identificador del CHECK de sexo.
     */
    private const string SEX_CONSTRAINT = 'ck_patient_sex';

    /**
     * Identificador del NOT NULL de documento y celular para registros nuevos.
     */
    private const string DOCUMENT_NOT_NULL_CONSTRAINT = 'ck_patient_document_required';

    private const string PHONE_NOT_NULL_CONSTRAINT = 'ck_patient_phone_required';

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $this->addOptionalColumns();
        $this->addDocumentAndPhoneConstraints();
        $this->addSexConstraint();
        $this->addNewRowsNotNullChecks();
        $this->extendAuditTrigger();
        $this->createIncompletePatientsReportView();
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared('DROP VIEW IF EXISTS vw_pacientes_incompletos');

        foreach ([
            self::DOCUMENT_TYPE_CONSTRAINT,
            self::DOCUMENT_NUMBER_CONSTRAINT,
            self::PHONE_CONSTRAINT,
            self::SEX_CONSTRAINT,
            self::DOCUMENT_NOT_NULL_CONSTRAINT,
            self::PHONE_NOT_NULL_CONSTRAINT,
        ] as $constraint) {
            DB::unprepared("ALTER TABLE patients DROP CONSTRAINT IF EXISTS {$constraint}");
        }

        DB::unprepared('ALTER TABLE patients DROP COLUMN IF EXISTS privacy_consent_by_user_id');
        DB::unprepared('ALTER TABLE patients DROP COLUMN IF EXISTS privacy_consent_at');
        DB::unprepared('ALTER TABLE patients DROP COLUMN IF EXISTS emergency_contact_phone');
        DB::unprepared('ALTER TABLE patients DROP COLUMN IF EXISTS emergency_contact_name');
        DB::unprepared('ALTER TABLE patients DROP COLUMN IF EXISTS address');
        DB::unprepared('ALTER TABLE patients DROP COLUMN IF EXISTS sex');
    }

    /**
     * Columnas opcionales de la ficha del paciente (RN-03).
     */
    private function addOptionalColumns(): void
    {
        DB::unprepared('ALTER TABLE patients ADD COLUMN IF NOT EXISTS sex VARCHAR(20) NULL');
        DB::unprepared('ALTER TABLE patients ADD COLUMN IF NOT EXISTS address VARCHAR(255) NULL');
        DB::unprepared('ALTER TABLE patients ADD COLUMN IF NOT EXISTS emergency_contact_name VARCHAR(150) NULL');
        DB::unprepared('ALTER TABLE patients ADD COLUMN IF NOT EXISTS emergency_contact_phone VARCHAR(40) NULL');
        DB::unprepared('ALTER TABLE patients ADD COLUMN IF NOT EXISTS privacy_consent_at TIMESTAMPTZ NULL');
        DB::unprepared(
            'ALTER TABLE patients ADD COLUMN IF NOT EXISTS privacy_consent_by_user_id BIGINT NULL'
            .' REFERENCES users(id) ON DELETE RESTRICT'
        );
    }

    /**
     * Tipo de documento restringido a CI o PASAPORTE y longitud por tipo.
     *
     * Las restricciones nacen `NOT VALID` para no rechazar las filas históricas:
     * los registros nuevos y cualquier UPDATE sí las cumplen.
     */
    private function addDocumentAndPhoneConstraints(): void
    {
        DB::unprepared(
            'ALTER TABLE patients DROP CONSTRAINT IF EXISTS '.self::DOCUMENT_TYPE_CONSTRAINT
        );
        DB::unprepared(
            'ALTER TABLE patients ADD CONSTRAINT '.self::DOCUMENT_TYPE_CONSTRAINT
            ." CHECK (document_type IS NULL OR document_type IN ('CI', 'PASAPORTE')) NOT VALID"
        );

        DB::unprepared(
            'ALTER TABLE patients DROP CONSTRAINT IF EXISTS '.self::DOCUMENT_NUMBER_CONSTRAINT
        );
        // CI boliviano: 6 a 10 dígitos. Pasaporte: alfanumérico de 5 a 20.
        DB::unprepared(
            'ALTER TABLE patients ADD CONSTRAINT '.self::DOCUMENT_NUMBER_CONSTRAINT
            ." CHECK (document_number IS NULL OR (document_type = 'CI' AND document_number ~ '^[0-9]{6,10}$')"
            ." OR (document_type = 'PASAPORTE' AND document_number ~ '^[A-Za-z0-9]{5,20}$')) NOT VALID"
        );

        DB::unprepared(
            'ALTER TABLE patients DROP CONSTRAINT IF EXISTS '.self::PHONE_CONSTRAINT
        );
        // Celular boliviano normalizado a +591 + 8 dígitos que empiezan en 6 o 7;
        // pasaporte admite formato internacional E.164 (+ y hasta 15 dígitos).
        DB::unprepared(
            'ALTER TABLE patients ADD CONSTRAINT '.self::PHONE_CONSTRAINT
            ." CHECK (phone IS NULL OR phone ~ '^\\+591[67][0-9]{7}$' OR phone ~ '^\\+[1-9][0-9]{7,14}$') NOT VALID"
        );
    }

    private function addSexConstraint(): void
    {
        DB::unprepared('ALTER TABLE patients DROP CONSTRAINT IF EXISTS '.self::SEX_CONSTRAINT);
        DB::unprepared(
            'ALTER TABLE patients ADD CONSTRAINT '.self::SEX_CONSTRAINT
            ." CHECK (sex IS NULL OR sex IN ('F', 'M', 'OTRO', 'NO_INFORMADO')) NOT VALID"
        );
    }

    /**
     * Documento y celular obligatorios solo para filas nuevas.
     *
     * Se implementa como CHECK sobre `created_at` en vez de `SET NOT NULL`: así
     * las filas históricas incompletas siguen existiendo (no se borra nada) y
     * cualquier alta nueva o edición queda completa.
     */
    private function addNewRowsNotNullChecks(): void
    {
        DB::unprepared(
            'ALTER TABLE patients DROP CONSTRAINT IF EXISTS '.self::DOCUMENT_NOT_NULL_CONSTRAINT
        );
        DB::unprepared(
            'ALTER TABLE patients ADD CONSTRAINT '.self::DOCUMENT_NOT_NULL_CONSTRAINT
            .' CHECK (document_type IS NOT NULL AND document_number IS NOT NULL) NOT VALID'
        );

        DB::unprepared(
            'ALTER TABLE patients DROP CONSTRAINT IF EXISTS '.self::PHONE_NOT_NULL_CONSTRAINT
        );
        DB::unprepared(
            'ALTER TABLE patients ADD CONSTRAINT '.self::PHONE_NOT_NULL_CONSTRAINT
            .' CHECK (phone IS NOT NULL) NOT VALID'
        );
    }

    /**
     * Vista de solo lectura con los pacientes antiguos incompletos.
     *
     * Reemplaza al borrado: recepción puede listarlos y completar la ficha sin
     * que la migración falle por datos históricos.
     */
    private function createIncompletePatientsReportView(): void
    {
        DB::unprepared(
            'CREATE OR REPLACE VIEW vw_pacientes_incompletos AS
             SELECT
                 p.id,
                 p.first_names,
                 p.last_names,
                 p.document_type,
                 p.document_number,
                 p.phone,
                 p.created_at,
                 ARRAY_REMOVE(ARRAY[
                     CASE WHEN p.document_type IS NULL OR p.document_number IS NULL THEN \'documento\' END,
                     CASE WHEN p.phone IS NULL THEN \'celular\' END
                 ], NULL) AS faltantes
             FROM patients p
             WHERE p.document_type IS NULL
                OR p.document_number IS NULL
                OR p.phone IS NULL'
        );
    }

    /**
     * El trigger de auditoría de pacientes pasa a incluir las columnas nuevas.
     */
    private function extendAuditTrigger(): void
    {
        DB::unprepared(
            "CREATE OR REPLACE FUNCTION fn_auditoria_pacientes()
             RETURNS TRIGGER
             LANGUAGE plpgsql
             AS \$\$
             DECLARE
                 v_actor_user_id BIGINT;
             BEGIN
                 v_actor_user_id := NULLIF(current_setting('app.current_user_id', true), '')::BIGINT;

                 IF TG_OP = 'INSERT'
                     OR OLD.document_type IS DISTINCT FROM NEW.document_type
                     OR OLD.document_number IS DISTINCT FROM NEW.document_number
                     OR OLD.first_names IS DISTINCT FROM NEW.first_names
                     OR OLD.last_names IS DISTINCT FROM NEW.last_names
                     OR OLD.birth_date IS DISTINCT FROM NEW.birth_date
                     OR OLD.phone IS DISTINCT FROM NEW.phone
                     OR OLD.email IS DISTINCT FROM NEW.email
                     OR OLD.sex IS DISTINCT FROM NEW.sex
                     OR OLD.address IS DISTINCT FROM NEW.address
                     OR OLD.emergency_contact_name IS DISTINCT FROM NEW.emergency_contact_name
                     OR OLD.emergency_contact_phone IS DISTINCT FROM NEW.emergency_contact_phone
                     OR OLD.privacy_consent_at IS DISTINCT FROM NEW.privacy_consent_at
                     OR OLD.privacy_consent_by_user_id IS DISTINCT FROM NEW.privacy_consent_by_user_id
                     OR OLD.is_active IS DISTINCT FROM NEW.is_active
                 THEN
                     INSERT INTO audit_events (actor_user_id, entity_name, entity_id, operation, changed_fields, occurred_at)
                     VALUES (
                         v_actor_user_id,
                         'patients',
                         NEW.id,
                         TG_OP,
                         jsonb_build_object(
                             'document_type', NEW.document_type,
                             'document_number', NEW.document_number,
                             'first_names', NEW.first_names,
                             'last_names', NEW.last_names,
                             'phone', NEW.phone,
                             'email', NEW.email,
                             'sex', NEW.sex,
                             'address', NEW.address,
                             'emergency_contact_name', NEW.emergency_contact_name,
                             'emergency_contact_phone', NEW.emergency_contact_phone,
                             'privacy_consent_at', NEW.privacy_consent_at,
                             'is_active', NEW.is_active,
                             'db_user', CURRENT_USER
                         ),
                         CURRENT_TIMESTAMP
                     );
                 END IF;

                 RETURN NEW;
             END;
             \$\$"
        );
    }
};

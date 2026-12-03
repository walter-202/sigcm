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
     * Identificador del CHECK de sexo.
     */
    private const string SEX_CONSTRAINT = 'ck_patient_sex';

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $this->addOptionalColumns();
        $this->addDocumentTypeConstraint();
        $this->addSexConstraint();
        $this->addPatientDataValidationTrigger();
        $this->extendAuditTrigger();
        $this->createIncompletePatientsReportView();
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared('DROP VIEW IF EXISTS vw_pacientes_incompletos');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_validar_datos_paciente ON patients');
        DB::unprepared('DROP FUNCTION IF EXISTS fn_validar_datos_paciente()');

        // Incluye los CHECK de una versión previa de esta misma migración, por si
        // la base ya los tenía aplicados antes del cambio a trigger.
        foreach ([
            self::DOCUMENT_TYPE_CONSTRAINT,
            self::SEX_CONSTRAINT,
            'ck_patient_document_number_by_type',
            'ck_patient_phone_format',
            'ck_patient_document_required',
            'ck_patient_phone_required',
        ] as $constraint) {
            DB::unprepared("ALTER TABLE patients DROP CONSTRAINT IF EXISTS {$constraint}");
        }

        // Restaura la función de auditoría anterior a esta migración.
        $this->restorePreviousAuditTrigger();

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
     * Tipo de documento restringido a CI o PASAPORTE.
     *
     * El tipo se valida con un CHECK porque es un dato nuevo: las filas
     * históricas ya usan CI y el catálogo no cambia de forma retroactiva.
     */
    private function addDocumentTypeConstraint(): void
    {
        DB::unprepared(
            'ALTER TABLE patients DROP CONSTRAINT IF EXISTS '.self::DOCUMENT_TYPE_CONSTRAINT
        );
        DB::unprepared(
            'ALTER TABLE patients ADD CONSTRAINT '.self::DOCUMENT_TYPE_CONSTRAINT
            ." CHECK (document_type IS NULL OR document_type IN ('CI', 'PASAPORTE')) NOT VALID"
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
     * Valida documento y celular en un trigger, no en un CHECK.
     *
     * Un CHECK `NOT VALID` también se evalúa en cada UPDATE, así que editar el
     * nombre de un paciente histórico con un celular viejo (`+591 71548210`)
     * fallaba. El trigger aplica las reglas solo cuando la fila es nueva o
     * cuando el documento/celular cambió, y exige los obligatorios en altas.
     * Así los datos históricos siguen editables y se corrigen de a poco.
     */
    private function addPatientDataValidationTrigger(): void
    {
        DB::unprepared(
            'CREATE OR REPLACE FUNCTION fn_validar_datos_paciente()
             RETURNS TRIGGER
             LANGUAGE plpgsql
             AS $$
             DECLARE
                 v_documento_cambio BOOLEAN;
                 v_celular_cambio BOOLEAN;
             BEGIN
                 IF TG_OP = \'INSERT\' THEN
                     v_documento_cambio := TRUE;
                     v_celular_cambio := TRUE;
                 ELSE
                     v_documento_cambio := OLD.document_type IS DISTINCT FROM NEW.document_type
                         OR OLD.document_number IS DISTINCT FROM NEW.document_number;
                     v_celular_cambio := OLD.phone IS DISTINCT FROM NEW.phone;
                 END IF;

                 -- Tipo de documento: solo se admite CI o PASAPORTE.
                 IF NEW.document_type IS NOT NULL
                     AND NEW.document_type NOT IN (\'CI\', \'PASAPORTE\') THEN
                     RAISE EXCEPTION \'Tipo de documento no admitido: %\', NEW.document_type
                         USING ERRCODE = \'23514\';
                 END IF;

                 -- Documento obligatorio en altas y al modificarlo.
                 IF v_documento_cambio THEN
                     IF NEW.document_type IS NULL OR NEW.document_number IS NULL
                         OR btrim(NEW.document_number) = \'\' THEN
                         RAISE EXCEPTION \'El documento de identidad es obligatorio\'
                             USING ERRCODE = \'23502\';
                     END IF;

                     IF NEW.document_type = \'CI\'
                         AND NEW.document_number !~ \'^[0-9]{6,10}$\' THEN
                         RAISE EXCEPTION \'La cedula de identidad debe tener entre 6 y 10 digitos\'
                             USING ERRCODE = \'23514\';
                     END IF;

                     IF NEW.document_type = \'PASAPORTE\'
                         AND NEW.document_number !~ \'^[A-Za-z0-9]{5,20}$\' THEN
                         RAISE EXCEPTION \'El pasaporte debe tener entre 5 y 20 letras o digitos\'
                             USING ERRCODE = \'23514\';
                     END IF;
                 END IF;

                 -- Celular obligatorio en altas y al modificarlo.
                 IF v_celular_cambio THEN
                     IF NEW.phone IS NULL OR btrim(NEW.phone) = \'\' THEN
                         RAISE EXCEPTION \'El celular es obligatorio\'
                             USING ERRCODE = \'23502\';
                     END IF;

                     IF NEW.phone !~ \'^\\+591[67][0-9]{7}$\'
                         AND NEW.phone !~ \'^\\+[1-9][0-9]{7,14}$\' THEN
                         RAISE EXCEPTION \'Formato de celular no valido: %\', NEW.phone
                             USING ERRCODE = \'23514\';
                     END IF;
                 END IF;

                 RETURN NEW;
             END;
             $$'
        );

        DB::unprepared('DROP TRIGGER IF EXISTS trg_validar_datos_paciente ON patients');
        DB::unprepared(
            'CREATE TRIGGER trg_validar_datos_paciente
             BEFORE INSERT OR UPDATE ON patients
             FOR EACH ROW
             EXECUTE FUNCTION fn_validar_datos_paciente()'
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
        DB::unprepared($this->extendedAuditTriggerSql());
    }

    /**
     * Restaura la versión previa del trigger de auditoría (`sql/02`).
     *
     * Sin esto, un rollback dejaba la función esperando columnas que la propia
     * migración acababa de eliminar y el trigger fallaba en cada UPDATE.
     */
    private function restorePreviousAuditTrigger(): void
    {
        DB::unprepared($this->previousAuditTriggerSql());
    }

    private function extendedAuditTriggerSql(): string
    {
        return "CREATE OR REPLACE FUNCTION fn_auditoria_pacientes()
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
             \$\$";
    }

    private function previousAuditTriggerSql(): string
    {
        return "CREATE OR REPLACE FUNCTION fn_auditoria_pacientes()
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
                     OR OLD.birth_date IS DISTINCT FROM NEW.birth_date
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
                             'is_active', NEW.is_active,
                             'db_user', CURRENT_USER
                         ),
                         CURRENT_TIMESTAMP
                     );
                 END IF;

                 RETURN NEW;
             END;
             \$\$";
    }
};

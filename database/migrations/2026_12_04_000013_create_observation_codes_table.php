<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Catálogo clínico `observation_codes` y validación de rangos plausibles
 * en PostgreSQL 17 para signos vitales y antropometría (#24).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('observation_codes')) {
            Schema::create('observation_codes', function (Blueprint $table): void {
                $table->string('code', 70)->primary();
                $table->string('label', 120);
                $table->string('unit', 32);
                $table->boolean('is_numeric')->default(true);
                $table->decimal('plausible_min', 10, 3)->nullable();
                $table->decimal('plausible_max', 10, 3)->nullable();
                $table->decimal('normal_min', 10, 3)->nullable();
                $table->decimal('normal_max', 10, 3)->nullable();
                $table->smallInteger('sort_order')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestampsTz();
            });
        }

        $now = now();
        $rows = [
            [
                'code' => 'blood_pressure',
                'label' => 'Presión arterial (PA)',
                'unit' => 'mmHg',
                'is_numeric' => false,
                'plausible_min' => null,
                'plausible_max' => null,
                'normal_min' => null,
                'normal_max' => null,
                'sort_order' => 10,
                'is_active' => true,
            ],
            [
                'code' => 'systolic_bp',
                'label' => 'PA sistólica',
                'unit' => 'mmHg',
                'is_numeric' => true,
                'plausible_min' => 50.000,
                'plausible_max' => 260.000,
                'normal_min' => 90.000,
                'normal_max' => 139.000,
                'sort_order' => 11,
                'is_active' => true,
            ],
            [
                'code' => 'diastolic_bp',
                'label' => 'PA diastólica',
                'unit' => 'mmHg',
                'is_numeric' => true,
                'plausible_min' => 30.000,
                'plausible_max' => 160.000,
                'normal_min' => 60.000,
                'normal_max' => 89.000,
                'sort_order' => 12,
                'is_active' => true,
            ],
            [
                'code' => 'heart_rate',
                'label' => 'Frecuencia cardíaca (FC)',
                'unit' => 'lpm',
                'is_numeric' => true,
                'plausible_min' => 25.000,
                'plausible_max' => 240.000,
                'normal_min' => 60.000,
                'normal_max' => 100.000,
                'sort_order' => 20,
                'is_active' => true,
            ],
            [
                'code' => 'respiratory_rate',
                'label' => 'Frecuencia respiratoria (FR)',
                'unit' => 'rpm',
                'is_numeric' => true,
                'plausible_min' => 6.000,
                'plausible_max' => 60.000,
                'normal_min' => 12.000,
                'normal_max' => 20.000,
                'sort_order' => 30,
                'is_active' => true,
            ],
            [
                'code' => 'temperature',
                'label' => 'Temperatura corporal',
                'unit' => '°C',
                'is_numeric' => true,
                'plausible_min' => 32.000,
                'plausible_max' => 43.000,
                'normal_min' => 36.000,
                'normal_max' => 37.500,
                'sort_order' => 40,
                'is_active' => true,
            ],
            [
                'code' => 'spo2',
                'label' => 'Saturación de oxígeno (SpO2)',
                'unit' => '%',
                'is_numeric' => true,
                'plausible_min' => 40.000,
                'plausible_max' => 100.000,
                'normal_min' => 95.000,
                'normal_max' => 100.000,
                'sort_order' => 50,
                'is_active' => true,
            ],
            [
                'code' => 'weight',
                'label' => 'Peso',
                'unit' => 'kg',
                'is_numeric' => true,
                'plausible_min' => 1.000,
                'plausible_max' => 350.000,
                'normal_min' => null,
                'normal_max' => null,
                'sort_order' => 60,
                'is_active' => true,
            ],
            [
                'code' => 'height',
                'label' => 'Talla',
                'unit' => 'cm',
                'is_numeric' => true,
                'plausible_min' => 30.000,
                'plausible_max' => 250.000,
                'normal_min' => null,
                'normal_max' => null,
                'sort_order' => 70,
                'is_active' => true,
            ],
            [
                'code' => 'bmi',
                'label' => 'Índice de masa corporal (IMC)',
                'unit' => 'kg/m²',
                'is_numeric' => true,
                'plausible_min' => 10.000,
                'plausible_max' => 80.000,
                'normal_min' => 18.500,
                'normal_max' => 24.900,
                'sort_order' => 80,
                'is_active' => true,
            ],
        ];

        foreach ($rows as $row) {
            DB::table('observation_codes')->updateOrInsert(
                ['code' => $row['code']],
                [
                    ...$row,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            );
        }

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fn_validar_observacion_clinica()
            RETURNS TRIGGER
            LANGUAGE plpgsql
            AS $$
            DECLARE
                v_cat RECORD;
                v_sys_cat RECORD;
                v_dia_cat RECORD;
                v_match TEXT[];
                v_sys NUMERIC;
                v_dia NUMERIC;
            BEGIN
                SELECT code, label, unit, is_numeric, plausible_min, plausible_max
                INTO v_cat
                FROM observation_codes
                WHERE code = NEW.code;

                IF NOT FOUND THEN
                    RETURN NEW;
                END IF;

                IF NEW.unit_code IS NULL OR btrim(NEW.unit_code) = '' THEN
                    NEW.unit_code := v_cat.unit;
                END IF;

                IF v_cat.is_numeric AND NEW.value_number IS NOT NULL THEN
                    IF (v_cat.plausible_min IS NOT NULL AND NEW.value_number < v_cat.plausible_min)
                        OR (v_cat.plausible_max IS NOT NULL AND NEW.value_number > v_cat.plausible_max) THEN
                        RAISE EXCEPTION 'El valor de "%" (% %) está fuera del rango plausible (% a %).',
                            v_cat.label,
                            NEW.value_number,
                            v_cat.unit,
                            v_cat.plausible_min,
                            v_cat.plausible_max
                            USING ERRCODE = '22003';
                    END IF;
                END IF;

                IF NEW.code = 'blood_pressure' AND NEW.value_text IS NOT NULL THEN
                    v_match := regexp_match(btrim(NEW.value_text), '^([0-9]+(?:\.[0-9]+)?)\s*/\s*([0-9]+(?:\.[0-9]+)?)$');

                    IF v_match IS NULL THEN
                        RAISE EXCEPTION 'La presión arterial debe registrarse como sistólica/diastólica (ej. 120/80).'
                            USING ERRCODE = '22023';
                    END IF;

                    v_sys := v_match[1]::numeric;
                    v_dia := v_match[2]::numeric;

                    IF v_sys <= v_dia THEN
                        RAISE EXCEPTION 'La presión sistólica (%) debe ser mayor que la diastólica (%).',
                            v_sys,
                            v_dia
                            USING ERRCODE = '22023';
                    END IF;

                    SELECT plausible_min, plausible_max INTO v_sys_cat FROM observation_codes WHERE code = 'systolic_bp';
                    SELECT plausible_min, plausible_max INTO v_dia_cat FROM observation_codes WHERE code = 'diastolic_bp';

                    IF v_sys_cat IS NOT NULL AND (
                        (v_sys_cat.plausible_min IS NOT NULL AND v_sys < v_sys_cat.plausible_min)
                        OR (v_sys_cat.plausible_max IS NOT NULL AND v_sys > v_sys_cat.plausible_max)
                    ) THEN
                        RAISE EXCEPTION 'La presión sistólica (% mmHg) está fuera del rango plausible (% a %).',
                            v_sys,
                            v_sys_cat.plausible_min,
                            v_sys_cat.plausible_max
                            USING ERRCODE = '22003';
                    END IF;

                    IF v_dia_cat IS NOT NULL AND (
                        (v_dia_cat.plausible_min IS NOT NULL AND v_dia < v_dia_cat.plausible_min)
                        OR (v_dia_cat.plausible_max IS NOT NULL AND v_dia > v_dia_cat.plausible_max)
                    ) THEN
                        RAISE EXCEPTION 'La presión diastólica (% mmHg) está fuera del rango plausible (% a %).',
                            v_dia,
                            v_dia_cat.plausible_min,
                            v_dia_cat.plausible_max
                            USING ERRCODE = '22003';
                    END IF;
                END IF;

                RETURN NEW;
            END;
            $$;

            DROP TRIGGER IF EXISTS trg_validar_observacion_clinica ON clinical_observations;
            CREATE TRIGGER trg_validar_observacion_clinica
                BEFORE INSERT OR UPDATE ON clinical_observations
                FOR EACH ROW
                EXECUTE FUNCTION fn_validar_observacion_clinica();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_validar_observacion_clinica ON clinical_observations;
            DROP FUNCTION IF EXISTS fn_validar_observacion_clinica();
            SQL);

        Schema::dropIfExists('observation_codes');
    }
};

<?php

declare(strict_types=1);

namespace App\Support\Clinical;

use App\Data\Clinical\VitalSignAssessment;
use App\Models\ClinicalObservation;
use App\Models\ObservationCode;
use Illuminate\Support\Collection;

/**
 * Evaluación clínica, validación plausible y cálculo de IMC basados en
 * el catálogo `observation_codes` en PostgreSQL (#24).
 */
final class VitalSignEvaluator
{
    /** @var Collection<string, ObservationCode>|null */
    private ?Collection $catalog = null;

    /**
     * @return Collection<string, ObservationCode>
     */
    public function catalog(): Collection
    {
        if ($this->catalog === null) {
            $this->catalog = ObservationCode::activeCatalog()->keyBy('code');
        }

        return $this->catalog;
    }

    public function find(?string $code): ?ObservationCode
    {
        if ($code === null || $code === '') {
            return null;
        }

        return $this->catalog()->get($code) ?? ObservationCode::query()->find($code);
    }

    /**
     * Opciones elegibles manualmente en el formulario (excluye subcódigos de PA e IMC calculado).
     *
     * @return array<string, string>
     */
    public function selectableOptions(): array
    {
        return $this->catalog()
            ->reject(static fn (ObservationCode $item): bool => in_array($item->code, ['systolic_bp', 'diastolic_bp', 'bmi'], true))
            ->mapWithKeys(static fn (ObservationCode $item): array => [$item->code => $item->label])
            ->all();
    }

    public function labelFor(?string $code): string
    {
        $entry = $this->find($code);

        return $entry !== null ? $entry->label : (string) $code;
    }

    public function unitFor(?string $code): ?string
    {
        return $this->find($code)?->unit;
    }

    public function isNumeric(?string $code): bool
    {
        $item = $this->find($code);

        return $item !== null ? $item->is_numeric : true;
    }

    /**
     * @return array{systolic: float, diastolic: float}|null
     */
    public function parseBloodPressure(?string $valueText): ?array
    {
        if ($valueText === null || trim($valueText) === '') {
            return null;
        }

        if (preg_match('/^\s*(\d+(?:\.\d+)?)\s*\/\s*(\d+(?:\.\d+)?)\s*$/', $valueText, $matches) !== 1) {
            return null;
        }

        return [
            'systolic' => (float) $matches[1],
            'diastolic' => (float) $matches[2],
        ];
    }

    public function formatBloodPressure(float $systolic, float $diastolic): string
    {
        return $this->formatNumber($systolic).'/'.$this->formatNumber($diastolic);
    }

    /**
     * Valida que los valores estén dentro de los límites plausibles del catálogo.
     * Devuelve `null` si es válido o un mensaje en español si bloquea.
     */
    public function validatePlausible(
        ?string $code,
        mixed $valueNumber = null,
        mixed $valueText = null,
        mixed $systolic = null,
        mixed $diastolic = null,
    ): ?string {
        if ($code === null || $code === '') {
            return null;
        }

        if ($code === 'blood_pressure') {
            $parsed = (is_numeric($systolic) && is_numeric($diastolic))
                ? ['systolic' => (float) $systolic, 'diastolic' => (float) $diastolic]
                : $this->parseBloodPressure(is_string($valueText) ? $valueText : null);

            if ($parsed === null) {
                return (string) __('sigcm.consultation.vitals.errors.bp_format');
            }

            if ($parsed['systolic'] <= $parsed['diastolic']) {
                return (string) __('sigcm.consultation.vitals.errors.bp_systolic_gt_diastolic', [
                    'sys' => $this->formatNumber($parsed['systolic']),
                    'dia' => $this->formatNumber($parsed['diastolic']),
                ]);
            }

            $sysError = $this->checkNumericBounds($this->find('systolic_bp'), $parsed['systolic']);
            if ($sysError !== null) {
                return $sysError;
            }

            return $this->checkNumericBounds($this->find('diastolic_bp'), $parsed['diastolic']);
        }

        if (! is_numeric($valueNumber)) {
            return null;
        }

        return $this->checkNumericBounds($this->find($code), (float) $valueNumber);
    }

    public function evaluate(
        string $code,
        mixed $valueNumber = null,
        mixed $valueText = null,
        mixed $systolic = null,
        mixed $diastolic = null,
    ): VitalSignAssessment {
        $entry = $this->find($code);
        $label = $entry !== null ? $entry->label : $code;
        $unit = $entry !== null ? $entry->unit : '';

        if ($code === 'blood_pressure') {
            return $this->evaluateBloodPressure($label, $unit, $valueText, $systolic, $diastolic);
        }

        if ($entry === null || ! is_numeric($valueNumber)) {
            return new VitalSignAssessment(
                status: 'neutral',
                color: 'gray',
                label: $label,
                badgeText: (string) __('sigcm.consultation.vitals.status.pending'),
                referenceRange: $this->formatRange($entry?->normal_min, $entry?->normal_max, $unit),
                unit: $unit,
            );
        }

        $value = (float) $valueNumber;
        $range = $this->formatRange($entry->normal_min, $entry->normal_max, $unit);

        if (($entry->plausible_min !== null && $value < $entry->plausible_min)
            || ($entry->plausible_max !== null && $value > $entry->plausible_max)) {
            return new VitalSignAssessment(
                status: 'invalid',
                color: 'danger',
                label: $label,
                badgeText: (string) __('sigcm.consultation.vitals.status.invalid'),
                referenceRange: $range,
                unit: $unit,
                alertMessage: "{$label}: {$this->formatNumber($value)} {$unit}",
            );
        }

        if ($entry->normal_min === null && $entry->normal_max === null) {
            return new VitalSignAssessment(
                status: 'neutral',
                color: 'gray',
                label: $label,
                badgeText: (string) __('sigcm.consultation.vitals.status.neutral'),
                referenceRange: null,
                unit: $unit,
            );
        }

        if ($entry->normal_min !== null && $value < $entry->normal_min) {
            return new VitalSignAssessment(
                status: 'low',
                color: 'warning',
                label: $label,
                badgeText: (string) __('sigcm.consultation.vitals.status.low'),
                referenceRange: $range,
                unit: $unit,
                alertMessage: "{$label}: {$this->formatNumber($value)} {$unit} ({$range})",
            );
        }

        if ($entry->normal_max !== null && $value > $entry->normal_max) {
            return new VitalSignAssessment(
                status: 'high',
                color: 'warning',
                label: $label,
                badgeText: (string) __('sigcm.consultation.vitals.status.high'),
                referenceRange: $range,
                unit: $unit,
                alertMessage: "{$label}: {$this->formatNumber($value)} {$unit} ({$range})",
            );
        }

        return new VitalSignAssessment(
            status: 'normal',
            color: 'success',
            label: $label,
            badgeText: (string) __('sigcm.consultation.vitals.status.normal'),
            referenceRange: $range,
            unit: $unit,
        );
    }

    public function evaluateObservation(ClinicalObservation $observation): VitalSignAssessment
    {
        return $this->evaluate(
            code: (string) $observation->getAttribute('code'),
            valueNumber: $observation->getAttribute('value_number'),
            valueText: $observation->getAttribute('value_text'),
        );
    }

    /**
     * Calcula IMC = peso(kg) / (talla(m))^2 redondeado a 1 decimal.
     *
     * @param  array<array-key, mixed>  $rows
     */
    public function computeBmiFromRows(array $rows): ?float
    {
        $weight = null;
        $height = null;

        foreach ($rows as $row) {
            if (! is_array($row) || ! is_numeric($row['value_number'] ?? null)) {
                continue;
            }

            $code = (string) ($row['code'] ?? '');
            $val = (float) $row['value_number'];

            if ($code === 'weight' && $this->validatePlausible('weight', $val) === null) {
                $weight = $val;
            }

            if ($code === 'height' && $this->validatePlausible('height', $val) === null) {
                $height = $val;
            }
        }

        if ($weight === null || $height === null || $height <= 0.0) {
            return null;
        }

        $meters = $height / 100.0;

        return round($weight / ($meters * $meters), 1);
    }

    /**
     * Normaliza la fila antes de persistir: compone `value_text` desde PA dual
     * y bloquea cualquier alteración manual de `unit_code` fijando la del catálogo.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function normalizeObservationPayload(array $data): array
    {
        $code = (string) ($data['code'] ?? '');
        $entry = $this->find($code);
        $isNumeric = $entry !== null ? $entry->is_numeric : true;

        if ($code === 'blood_pressure') {
            $sys = $data['systolic'] ?? null;
            $dia = $data['diastolic'] ?? null;

            if (is_numeric($sys) && is_numeric($dia)) {
                $data['value_text'] = $this->formatBloodPressure((float) $sys, (float) $dia);
            }
            $data['value_number'] = null;
        } elseif ($isNumeric) {
            $data['value_text'] = null;
        } else {
            $data['value_number'] = null;
        }

        unset($data['systolic'], $data['diastolic']);

        $data['unit_code'] = $entry !== null ? $entry->unit : ($data['unit_code'] ?? null);
        $data['observed_at'] = $data['observed_at'] ?? now();
        $data['created_at'] = $data['created_at'] ?? now();

        return $data;
    }

    public function formatNumber(float $value): string
    {
        $formatted = number_format($value, 3, '.', '');
        $trimmed = rtrim(rtrim($formatted, '0'), '.');

        return $trimmed === '' ? '0' : $trimmed;
    }

    private function evaluateBloodPressure(
        string $label,
        string $unit,
        mixed $valueText,
        mixed $systolic,
        mixed $diastolic,
    ): VitalSignAssessment {
        $sysCat = $this->find('systolic_bp');
        $diaCat = $this->find('diastolic_bp');
        $range = '90-139 / 60-89 mmHg';

        $parsed = (is_numeric($systolic) && is_numeric($diastolic))
            ? ['systolic' => (float) $systolic, 'diastolic' => (float) $diastolic]
            : $this->parseBloodPressure(is_string($valueText) ? $valueText : null);

        if ($parsed === null) {
            return new VitalSignAssessment(
                status: 'neutral',
                color: 'gray',
                label: $label,
                badgeText: (string) __('sigcm.consultation.vitals.status.pending'),
                referenceRange: $range,
                unit: $unit,
            );
        }

        $sys = $parsed['systolic'];
        $dia = $parsed['diastolic'];

        if ($sys <= $dia
            || $this->checkNumericBounds($sysCat, $sys) !== null
            || $this->checkNumericBounds($diaCat, $dia) !== null) {
            return new VitalSignAssessment(
                status: 'invalid',
                color: 'danger',
                label: $label,
                badgeText: (string) __('sigcm.consultation.vitals.status.invalid'),
                referenceRange: $range,
                unit: $unit,
                alertMessage: "{$label}: {$this->formatBloodPressure($sys, $dia)} {$unit}",
            );
        }

        $sysMax = $sysCat !== null ? ($sysCat->normal_max ?? 139.0) : 139.0;
        $sysMin = $sysCat !== null ? ($sysCat->normal_min ?? 90.0) : 90.0;
        $diaMax = $diaCat !== null ? ($diaCat->normal_max ?? 89.0) : 89.0;
        $diaMin = $diaCat !== null ? ($diaCat->normal_min ?? 60.0) : 60.0;

        if ($sys > $sysMax || $dia > $diaMax) {
            return new VitalSignAssessment(
                status: 'high',
                color: ($sys >= 140.0 || $dia >= 90.0) ? 'danger' : 'warning',
                label: $label,
                badgeText: (string) __('sigcm.consultation.vitals.status.high'),
                referenceRange: $range,
                unit: $unit,
                alertMessage: "{$label}: {$this->formatBloodPressure($sys, $dia)} {$unit} ({$range})",
            );
        }

        if ($sys < $sysMin || $dia < $diaMin) {
            return new VitalSignAssessment(
                status: 'low',
                color: 'warning',
                label: $label,
                badgeText: (string) __('sigcm.consultation.vitals.status.low'),
                referenceRange: $range,
                unit: $unit,
                alertMessage: "{$label}: {$this->formatBloodPressure($sys, $dia)} {$unit} ({$range})",
            );
        }

        return new VitalSignAssessment(
            status: 'normal',
            color: 'success',
            label: $label,
            badgeText: (string) __('sigcm.consultation.vitals.status.normal'),
            referenceRange: $range,
            unit: $unit,
        );
    }

    private function checkNumericBounds(?ObservationCode $entry, float $value): ?string
    {
        if ($entry === null) {
            return null;
        }

        if (($entry->plausible_min !== null && $value < $entry->plausible_min)
            || ($entry->plausible_max !== null && $value > $entry->plausible_max)) {
            return (string) __('sigcm.consultation.vitals.errors.out_of_plausible', [
                'label' => $entry->label,
                'value' => $this->formatNumber($value),
                'unit' => $entry->unit,
                'min' => $this->formatNumber((float) ($entry->plausible_min ?? 0.0)),
                'max' => $this->formatNumber((float) ($entry->plausible_max ?? 0.0)),
            ]);
        }

        return null;
    }

    private function formatRange(?float $min, ?float $max, string $unit): ?string
    {
        if ($min === null && $max === null) {
            return null;
        }

        $minStr = $min !== null ? $this->formatNumber($min) : '';
        $maxStr = $max !== null ? $this->formatNumber($max) : '';

        return trim("{$minStr}-{$maxStr} {$unit}");
    }
}

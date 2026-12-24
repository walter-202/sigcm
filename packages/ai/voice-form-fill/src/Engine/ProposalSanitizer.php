<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill\Engine;

use DateTimeImmutable;
use Walter\VoiceFormFill\Protocol\FieldProposal;
use Walter\VoiceFormFill\Protocol\FillProposal;
use Walter\VoiceFormFill\Protocol\FormDefinition;
use Walter\VoiceFormFill\Protocol\FormField;
use Walter\VoiceFormFill\Protocol\FormFieldType;

/**
 * Sanitiza la salida cruda de un modelo IA contra el esquema del formulario.
 *
 * Descarta campos inexistentes, no rellenables, fuera de enum/tipo o sin evidencia
 * en la transcripción cuando el campo lo exige, y siempre marca `reviewRequired = true`.
 */
final class ProposalSanitizer
{
    public function __construct(private readonly float $minConfidence = 0.0) {}

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>  $currentValues
     */
    public function sanitize(
        FormDefinition $form,
        array $raw,
        string $transcript,
        array $currentValues = [],
    ): FillProposal {
        $fields = [];
        $seen = [];

        foreach ($this->extractFieldRows($raw) as $row) {
            $name = $row['name'] ?? null;
            if (! is_string($name)) {
                continue;
            }

            $definition = $form->field($name);

            if ($definition === null || ! $definition->fillable || isset($seen[$name])) {
                continue;
            }

            $confidence = $this->confidence($row['confidence'] ?? null);
            if ($confidence < $this->minConfidence) {
                continue;
            }

            $value = $this->coerce($definition, $row['value'] ?? null, $transcript);
            if ($value === null) {
                continue;
            }

            $fields[] = new FieldProposal(
                name: $name,
                value: $value,
                confidence: $confidence,
            );
            $seen[$name] = true;
        }

        $filled = array_map(static fn (FieldProposal $field): string => $field->name, $fields);
        $unfilled = [];

        foreach ($form->requiredNames() as $required) {
            if (! in_array($required, $filled, true) && $this->isBlankCurrent($currentValues[$required] ?? null)) {
                $unfilled[] = $required;
            }
        }

        $notes = $raw['notes'] ?? '';
        $notes = is_scalar($notes) ? trim(strip_tags((string) $notes)) : '';
        if (mb_strlen($notes) > 500) {
            $notes = mb_substr($notes, 0, 500);
        }

        return new FillProposal(
            formId: $form->id,
            fields: $fields,
            unfilled: $unfilled,
            notes: $notes,
            reviewRequired: true,
        );
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return list<array<string, mixed>>
     */
    private function extractFieldRows(array $raw): array
    {
        $rows = $raw['fields'] ?? [];
        if (! is_array($rows)) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $out[] = $row;
            }
        }

        return $out;
    }

    private function coerce(FormField $field, mixed $value, string $transcript): string|int|float|bool|null
    {
        if (! is_scalar($value)) {
            return null;
        }

        if (is_bool($value) && $field->type !== FormFieldType::Boolean) {
            return null;
        }

        $string = trim((string) $value);
        if ($string === '' && $field->type !== FormFieldType::Boolean) {
            return null;
        }

        $coerced = match ($field->type) {
            FormFieldType::Enum => $this->coerceEnum($field, $string),
            FormFieldType::Date => $this->coerceDate($string),
            FormFieldType::Email => $this->coerceEmail($string),
            FormFieldType::Tel => $this->coerceTel($string),
            FormFieldType::Integer => $this->coerceInteger($string),
            FormFieldType::Decimal => $this->coerceDecimal($string),
            FormFieldType::Boolean => $this->coerceBoolean($value),
            FormFieldType::String, FormFieldType::Text => $this->coerceString($string, $field->maxLength),
        };

        if ($coerced === null) {
            return null;
        }

        if ($field->requireTranscriptEvidence && ! TranscriptEvidence::contains($transcript, (string) $coerced)) {
            return null;
        }

        return $coerced;
    }

    private function coerceEnum(FormField $field, string $value): ?string
    {
        $options = $field->enum ?? [];
        foreach ($options as $option) {
            if (strcasecmp($option, $value) === 0) {
                return $option;
            }
        }

        $normalized = TranscriptEvidence::normalize($value);
        foreach ($options as $option) {
            if (TranscriptEvidence::normalize($option) === $normalized) {
                return $option;
            }
        }

        foreach ($field->enumAliases ?? [] as $option => $aliases) {
            if (! in_array($option, $options, true)) {
                continue;
            }
            foreach ($aliases as $alias) {
                if (TranscriptEvidence::normalize($alias) === $normalized) {
                    return $option;
                }
            }
        }

        return null;
    }

    private function coerceDate(string $value): ?string
    {
        $value = trim($value);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $match) === 1) {
            return $this->validIso((int) $match[1], (int) $match[2], (int) $match[3]);
        }

        if (preg_match('/^(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{4})$/', $value, $match) === 1) {
            return $this->validIso((int) $match[3], (int) $match[2], (int) $match[1]);
        }

        $months = [
            'enero' => 1, 'febrero' => 2, 'marzo' => 3, 'abril' => 4, 'mayo' => 5, 'junio' => 6,
            'julio' => 7, 'agosto' => 8, 'septiembre' => 9, 'setiembre' => 9, 'octubre' => 10,
            'noviembre' => 11, 'diciembre' => 12,
            'january' => 1, 'february' => 2, 'march' => 3, 'april' => 4, 'may' => 5, 'june' => 6,
            'july' => 7, 'august' => 8, 'september' => 9, 'october' => 10, 'november' => 11, 'december' => 12,
        ];

        if (preg_match('/^(\d{1,2})\s+de\s+([a-zA-Záéíóúñ]+)\s+de\s+(\d{4})$/u', mb_strtolower($value), $match) === 1) {
            $monthName = TranscriptEvidence::normalize($match[2]);
            $month = $months[$monthName] ?? $months[$match[2]] ?? null;
            if (is_int($month)) {
                return $this->validIso((int) $match[3], $month, (int) $match[1]);
            }
        }

        $dt = DateTimeImmutable::createFromFormat('Y-m-d', $value);

        return $dt instanceof DateTimeImmutable ? $dt->format('Y-m-d') : null;
    }

    private function validIso(int $year, int $month, int $day): ?string
    {
        if (! checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    private function coerceEmail(string $value): ?string
    {
        $email = filter_var($value, FILTER_VALIDATE_EMAIL);

        return is_string($email) ? $email : null;
    }

    private function coerceTel(string $value): ?string
    {
        $phone = preg_replace('/[^\d+]+/', '', $value);
        if (! is_string($phone) || mb_strlen($phone) < 6) {
            return null;
        }

        return $phone;
    }

    private function coerceInteger(string $value): ?int
    {
        if (preg_match('/^-?\d+$/', $value) !== 1) {
            return null;
        }

        $digits = ltrim($value, '-0');
        $canonical = $digits === '' ? '0' : (str_starts_with($value, '-') ? '-' : '').$digits;
        $number = filter_var($canonical, FILTER_VALIDATE_INT);

        return $number === false ? null : $number;
    }

    private function coerceDecimal(string $value): ?float
    {
        $normalized = str_replace(',', '.', $value);

        if (preg_match('/^-?\d+(?:\.\d+)?$/', $normalized) !== 1) {
            return null;
        }

        $number = (float) $normalized;

        return is_finite($number) ? $number : null;
    }

    private function coerceBoolean(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        $normalized = TranscriptEvidence::normalize((string) $value);

        return match ($normalized) {
            '1', 'true', 'si', 'yes', 'y' => true,
            '0', 'false', 'no', 'n' => false,
            default => null,
        };
    }

    private function coerceString(string $value, ?int $maxLength): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if ($maxLength !== null && mb_strlen($value) > $maxLength) {
            $value = mb_substr($value, 0, $maxLength);
        }

        return $value;
    }

    private function confidence(mixed $value): float
    {
        if (! is_numeric($value)) {
            return 0.5;
        }

        $confidence = (float) $value;

        return max(0.0, min(1.0, $confidence));
    }

    private function isBlankCurrent(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        if (is_string($value)) {
            return trim($value) === '';
        }

        if (is_array($value)) {
            return $value === [];
        }

        return false;
    }
}

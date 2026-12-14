<?php

declare(strict_types=1);

namespace App\Queries;

use App\Enums\DocumentType;
use App\Models\Patient;
use App\Support\Patients\PatientContactRules;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Detección de duplicados y formato enriquecido de selección de pacientes (#20).
 */
final class PacienteDuplicadoQuery
{
    public function findByDocument(
        string|DocumentType|null $documentType,
        ?string $documentNumber,
        ?int $ignorePatientId = null,
    ): ?Patient {
        $type = $this->resolveDocumentTypeValue($documentType);
        $number = trim((string) $documentNumber);

        if ($type === null || $number === '') {
            return null;
        }

        return Patient::query()
            ->when($ignorePatientId !== null, fn (Builder $query): Builder => $query->whereKeyNot($ignorePatientId))
            ->where('document_type', $type)
            ->whereRaw('LOWER(TRIM(document_number)) = LOWER(?)', [$number])
            ->orderBy('id')
            ->first();
    }

    /**
     * Busca posibles duplicados por nombre completo + fecha de nacimiento o por
     * teléfono normalizado (aviso no bloqueante).
     *
     * @return Collection<int, Patient>
     */
    public function findPossibleDuplicates(
        ?string $firstNames,
        ?string $lastNames,
        mixed $birthDate,
        ?string $phone,
        string|DocumentType|null $documentType = null,
        ?int $ignorePatientId = null,
    ): Collection {
        return collect($this->findPossibleDuplicateMatches(
            firstNames: $firstNames,
            lastNames: $lastNames,
            birthDate: $birthDate,
            phone: $phone,
            documentType: $documentType,
            ignorePatientId: $ignorePatientId,
        ))->pluck('patient');
    }

    /**
     * @return list<array{patient: Patient, reasons: list<string>}>
     */
    public function findPossibleDuplicateMatches(
        ?string $firstNames,
        ?string $lastNames,
        mixed $birthDate,
        ?string $phone,
        string|DocumentType|null $documentType = null,
        ?int $ignorePatientId = null,
    ): array {
        $first = trim((string) $firstNames);
        $last = trim((string) $lastNames);
        $parsedBirthDate = $this->parseBirthDate($birthDate);
        $hasNameBirthCriteria = $first !== '' && $last !== '' && $parsedBirthDate !== null;

        $normalizedPhone = $this->normalizeComparablePhone($phone, $documentType);
        $phoneDigits = $this->digits($normalizedPhone ?? $phone);
        $hasPhoneCriteria = $phoneDigits !== null && strlen($phoneDigits) >= 8;

        if (! $hasNameBirthCriteria && ! $hasPhoneCriteria) {
            return [];
        }

        $candidates = Patient::query()
            ->when($ignorePatientId !== null, fn (Builder $query): Builder => $query->whereKeyNot($ignorePatientId))
            ->where(function (Builder $query) use ($hasNameBirthCriteria, $first, $last, $parsedBirthDate, $hasPhoneCriteria, $normalizedPhone, $phoneDigits): void {
                if ($hasNameBirthCriteria) {
                    $query->orWhere(function (Builder $sub) use ($first, $last, $parsedBirthDate): void {
                        $sub->whereDate('birth_date', $parsedBirthDate)
                            ->whereRaw('unaccent(LOWER(TRIM(first_names))) = unaccent(LOWER(?))', [$first])
                            ->whereRaw('unaccent(LOWER(TRIM(last_names))) = unaccent(LOWER(?))', [$last]);
                    });
                }

                if ($hasPhoneCriteria) {
                    $query->orWhere(function (Builder $sub) use ($normalizedPhone, $phoneDigits): void {
                        if ($normalizedPhone !== null) {
                            $sub->where('phone', $normalizedPhone)
                                ->orWhereRaw("regexp_replace(COALESCE(phone, ''), '[^0-9]', '', 'g') = ?", [$phoneDigits]);

                            return;
                        }

                        $sub->whereRaw("regexp_replace(COALESCE(phone, ''), '[^0-9]', '', 'g') = ?", [$phoneDigits]);
                    });
                }
            })
            ->orderBy('id')
            ->limit(3)
            ->get();

        $normalizedFirst = mb_strtolower($first);
        $normalizedLast = mb_strtolower($last);

        return $candidates
            ->map(function (Patient $candidate) use ($hasNameBirthCriteria, $normalizedFirst, $normalizedLast, $parsedBirthDate, $hasPhoneCriteria, $normalizedPhone, $phoneDigits): array {
                $reasons = [];

                if (
                    $hasNameBirthCriteria
                    && $candidate->birth_date?->toDateString() === $parsedBirthDate
                    && mb_strtolower(trim($candidate->first_names)) === $normalizedFirst
                    && mb_strtolower(trim($candidate->last_names)) === $normalizedLast
                ) {
                    $reasons[] = (string) __('sigcm.patients.duplicates.match_name_birth');
                }

                $candidateDigits = $this->digits($candidate->phone);
                if (
                    $hasPhoneCriteria
                    && (($normalizedPhone !== null && $candidate->phone === $normalizedPhone) || ($candidateDigits !== null && $candidateDigits === $phoneDigits))
                ) {
                    $reasons[] = (string) __('sigcm.patients.duplicates.match_phone');
                }

                if ($reasons === [] && $hasNameBirthCriteria) {
                    $reasons[] = (string) __('sigcm.patients.duplicates.match_name_birth');
                }

                return [
                    'patient' => $candidate,
                    'reasons' => $reasons,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Etiqueta legible en el selector de citas: «Nombre Apellido · CI 123 · 48 años».
     */
    public function formatOptionLabel(Patient $patient): string
    {
        $parts = [$patient->full_name];

        if (filled($patient->document_number)) {
            $docPrefix = $patient->document_type_value?->shortLabel() ?? $patient->document_type;
            $parts[] = trim(($docPrefix ? "{$docPrefix} " : '').$patient->document_number);
        }

        if ($patient->age !== null) {
            $parts[] = (string) __('sigcm.patients.years_old', ['age' => $patient->age]);
        }

        return implode(' · ', $parts);
    }

    private function resolveDocumentTypeValue(string|DocumentType|null $documentType): ?string
    {
        if ($documentType instanceof DocumentType) {
            return $documentType->value;
        }

        $trimmed = trim((string) $documentType);

        return $trimmed === '' ? null : $trimmed;
    }

    private function parseBirthDate(mixed $birthDate): ?string
    {
        if ($birthDate instanceof CarbonInterface) {
            return $birthDate->toDateString();
        }

        if (! is_string($birthDate) || trim($birthDate) === '') {
            return null;
        }

        try {
            return Carbon::parse($birthDate)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    private function normalizeComparablePhone(?string $phone, string|DocumentType|null $documentType): ?string
    {
        if (blank($phone)) {
            return null;
        }

        $enum = $documentType instanceof DocumentType
            ? $documentType
            : DocumentType::tryFrom((string) $documentType);

        return PatientContactRules::normalizePhone($phone, $enum);
    }

    private function digits(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $value);

        return $digits === null || $digits === '' ? null : $digits;
    }
}

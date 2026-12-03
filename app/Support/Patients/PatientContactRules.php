<?php

declare(strict_types=1);

namespace App\Support\Patients;

use App\Enums\DocumentType;
use Closure;
use Illuminate\Support\Str;

/**
 * Reglas de documento y celular de la ficha del paciente (RN-03).
 *
 * La base impone las mismas restricciones con CHECK; esta clase normaliza y
 * valida en servidor para dar mensajes en español antes de llegar a PostgreSQL
 * y para que la regla valga también fuera del formulario (importaciones, API).
 */
final class PatientContactRules
{
    /**
     * Prefijo boliviano de celular.
     */
    public const string BOLIVIA_PREFIX = '+591';

    /**
     * Normaliza un celular boliviano a `+591XXXXXXXX`.
     *
     * Acepta `71234567`, `712 34567`, `+591 71234567`, `591-71234567`. Devuelve
     * `null` cuando el valor no es un celular boliviano válido (8 dígitos que
     * empiezan en 6 o 7).
     */
    public static function normalizeBolivianMobile(?string $value): ?string
    {
        $digits = self::digits($value);

        if ($digits === null) {
            return null;
        }

        // Quita el código de país si vino incluido (591 seguido de 8 dígitos).
        if (strlen($digits) === 11 && str_starts_with($digits, '591')) {
            $digits = substr($digits, 3);
        }

        if (strlen($digits) !== 8 || ! preg_match('/^[67][0-9]{7}$/', $digits)) {
            return null;
        }

        return self::BOLIVIA_PREFIX.$digits;
    }

    /**
     * Normaliza un teléfono internacional a formato E.164 (`+` y dígitos).
     *
     * Devuelve `null` si no alcanza el mínimo de E.164 (8 dígitos) o excede 15.
     */
    public static function normalizeInternationalPhone(?string $value): ?string
    {
        $digits = self::digits($value);

        if ($digits === null || strlen($digits) < 8 || strlen($digits) > 15) {
            return null;
        }

        return '+'.$digits;
    }

    /**
     * Normaliza según el tipo de documento: CI usa celular boliviano y
     * pasaporte usa formato internacional.
     */
    public static function normalizePhone(?string $value, ?DocumentType $documentType): ?string
    {
        return match ($documentType) {
            DocumentType::Ci => self::normalizeBolivianMobile($value),
            DocumentType::Passport => self::normalizeInternationalPhone($value),
            null => self::normalizeBolivianMobile($value) ?? self::normalizeInternationalPhone($value),
        };
    }

    /**
     * Regla de validación del número de documento según el tipo.
     *
     * @return Closure(string, mixed, Closure): void
     */
    public static function documentNumberRule(?Closure $typeResolver = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($typeResolver): void {
            if (blank($value)) {
                $fail(__('sigcm.patients.form.errors.document_required'));

                return;
            }

            $type = self::resolveType($typeResolver);
            $text = trim((string) $value);

            if ($type === DocumentType::Ci && ! preg_match('/^[0-9]{6,10}$/', $text)) {
                $fail(__('sigcm.patients.form.errors.ci_document'));

                return;
            }

            if ($type === DocumentType::Passport && ! preg_match('/^[A-Za-z0-9]{5,20}$/', $text)) {
                $fail(__('sigcm.patients.form.errors.passport_document'));
            }
        };
    }

    /**
     * Regla de validación del celular según el tipo de documento.
     *
     * @return Closure(string, mixed, Closure): void
     */
    public static function phoneRule(?Closure $typeResolver = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($typeResolver): void {
            if (blank($value)) {
                $fail(__('sigcm.patients.form.errors.phone_required'));

                return;
            }

            $type = self::resolveType($typeResolver);

            if (self::normalizePhone((string) $value, $type) === null) {
                $fail($type === DocumentType::Passport
                    ? __('sigcm.patients.form.errors.passport_phone')
                    : __('sigcm.patients.form.errors.ci_phone'));
            }
        };
    }

    /**
     * Normaliza los campos de contacto de los datos del formulario antes de
     * guardar. Deja el celular en formato canónico y el documento sin espacios.
     *
     * Si el celular no es interpretable se deja tal cual para que la validación
     * del formulario o la de la base den el mensaje correspondiente.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalizeFormData(array $data): array
    {
        if (array_key_exists('phone', $data) && is_string($data['phone'])) {
            $type = $data['document_type'] ?? null;

            $documentType = $type instanceof DocumentType
                ? $type
                : (is_string($type) ? DocumentType::tryFrom($type) : null);

            $normalized = self::normalizePhone($data['phone'], $documentType);

            if ($normalized !== null) {
                $data['phone'] = $normalized;
            }
        }

        if (array_key_exists('emergency_contact_phone', $data) && is_string($data['emergency_contact_phone'])) {
            $normalized = self::normalizeInternationalPhone($data['emergency_contact_phone']);

            if ($normalized !== null) {
                $data['emergency_contact_phone'] = $normalized;
            }
        }

        if (array_key_exists('document_number', $data) && is_string($data['document_number'])) {
            $data['document_number'] = trim($data['document_number']);
        }

        return $data;
    }

    /**
     * Mensaje legible del formato esperado según el tipo.
     */
    public static function phoneHelper(?DocumentType $documentType): string
    {
        return $documentType === DocumentType::Passport
            ? __('sigcm.patients.form.phone_helper_passport')
            : __('sigcm.patients.form.phone_helper_ci');
    }

    private static function resolveType(?Closure $typeResolver): ?DocumentType
    {
        $type = $typeResolver !== null ? $typeResolver() : null;

        if ($type instanceof DocumentType) {
            return $type;
        }

        if (is_string($type)) {
            return DocumentType::tryFrom($type);
        }

        return null;
    }

    private static function digits(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', Str::ascii($value));

        return $digits === '' ? null : $digits;
    }
}

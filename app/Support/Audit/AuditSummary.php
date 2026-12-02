<?php

declare(strict_types=1);

namespace App\Support\Audit;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Lang;
use Throwable;

/**
 * Traduce `audit_events.changed_fields` a una lista legible «campo: antes → después».
 *
 * Los triggers de PostgreSQL guardan el JSONB en varias formas: campos planos
 * (`reason`, `new_status`), el detalle genérico (`fields`, `previous`, `new`) y
 * el estado simple (`previous_status`, `new_status`). Esta clase unifica las
 * tres sin exponer contraseñas ni tokens, y usa las etiquetas de
 * `sigcm.fields.*` / `enums.*` cuando existen.
 */
final class AuditSummary
{
    private const string SECRET_MASK = '••••';

    /**
     * Claves técnicas que no aportan a la lectura y no deben mostrarse.
     *
     * @var list<string>
     */
    private const array OMITTED_KEYS = ['db_user', 'fields', 'previous', 'new'];

    /**
     * Claves que nunca deben exponerse aunque lleguen en el JSON.
     *
     * @var list<string>
     */
    private const array SENSITIVE_KEYS = ['password', 'remember_token', 'password_confirmation', 'token'];

    /**
     * Campos cuyo valor es el estado de la cita o de la consulta.
     *
     * @var list<string>
     */
    private const array STATUS_KEYS = ['status', 'previous_status', 'new_status'];

    /**
     * Campos de fecha/hora que no siguen la convención `*_at` u `*_date`.
     *
     * @var list<string>
     */
    private const array EXACT_TIMESTAMP_KEYS = ['occurred_at', 'recorded_at', 'observed_at'];

    /**
     * Claves técnicas del trigger que sí se muestran, con etiqueta propia.
     *
     * @var array<string, string>
     */
    private const array TRIGGER_CONTEXT_KEYS = [
        'system_actor' => 'sigcm.ui.audit.fields.system_actor',
    ];

    /**
     * Claves que solo acompañan a un id para mostrar su nombre legible; no se
     * listan por separado.
     *
     * @var list<string>
     */
    private const array REFERENCE_NAME_KEYS = ['user_name', 'doctor_name', 'patient_name', 'role_name', 'permission_name'];

    /**
     * Campos cuyo valor es un id de otra entidad: se muestra «#id · nombre»
     * cuando el nombre viaja en el mismo evento.
     *
     * @var array<string, array{label: string, name_key: string}>
     */
    private const array REFERENCE_KEYS = [
        'user_id' => ['label' => 'sigcm.ui.audit.fields.user_reference', 'name_key' => 'user_name'],
        'doctor_id' => ['label' => 'sigcm.ui.audit.fields.doctor_reference', 'name_key' => 'doctor_name'],
        'patient_id' => ['label' => 'sigcm.ui.audit.fields.patient_reference', 'name_key' => 'patient_name'],
        'role_id' => ['label' => 'sigcm.ui.audit.fields.role_reference', 'name_key' => 'role_name'],
        'permission_id' => ['label' => 'sigcm.ui.audit.fields.permission_reference', 'name_key' => 'permission_name'],
    ];

    public const string DATE_FORMAT = 'd/m/Y';

    public const string DATE_TIME_FORMAT = 'd/m/Y H:i';

    /**
     * Lista de líneas «campo: antes → después» listas para mostrar.
     *
     * @param  array<string, mixed>|string|null  $changedFields
     * @return list<string>
     */
    public static function lines(array|string|null $changedFields): array
    {
        $payload = self::decode($changedFields);

        if ($payload === []) {
            return [];
        }

        $lines = [];

        $detail = self::detailFields($payload);

        foreach ($detail['fields'] as $field) {
            $hasBefore = array_key_exists((string) $field, $detail['previous']);
            $hasAfter = array_key_exists((string) $field, $detail['new']);

            $lines[] = self::line(
                (string) $field,
                $hasBefore ? $detail['previous'][$field] : null,
                $hasAfter ? $detail['new'][$field] : null,
                $hasBefore,
                $payload,
            );
        }

        $previousStatus = $payload['previous_status'] ?? null;
        $newStatus = $payload['new_status'] ?? null;

        if (filled($previousStatus) || filled($newStatus)) {
            $lines[] = self::statusLine($previousStatus, $newStatus);
        }

        foreach ($payload as $key => $value) {
            $key = (string) $key;

            if (in_array($key, [...self::OMITTED_KEYS, ...self::REFERENCE_NAME_KEYS, 'previous_status', 'new_status'], true)) {
                continue;
            }

            $lines[] = self::line($key, null, $value, hasBefore: false, payload: $payload);
        }

        return array_values(array_unique($lines));
    }

    /**
     * Línea única para el listado compacto de la tabla.
     *
     * @param  array<string, mixed>|string|null  $changedFields
     */
    public static function inline(array|string|null $changedFields, string $separator = ' · '): string
    {
        return implode($separator, self::lines($changedFields));
    }

    /**
     * @param  array<string, mixed>|string|null  $changedFields
     * @return array<string, mixed>
     */
    private static function decode(array|string|null $changedFields): array
    {
        if (is_string($changedFields)) {
            $decoded = json_decode($changedFields, true);

            return is_array($decoded) ? $decoded : [];
        }

        return $changedFields ?? [];
    }

    /**
     * Nombre legible del id, si el evento lo trae.
     *
     * Los triggers pueden guardar `user_name` (valor nuevo) o
     * `previous_user_name` (valor anterior). Si solo hay un nombre y el id
     * cambió, se usa solo para el lado nuevo.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function referenceName(string $key, string $id, array $payload, ?string $side): ?string
    {
        $nameKey = self::REFERENCE_KEYS[$key]['name_key'];
        $sideKey = $side === 'previous' ? "previous_{$nameKey}" : $nameKey;

        if (isset($payload[$sideKey]) && is_string($payload[$sideKey]) && $payload[$sideKey] !== '') {
            return $payload[$sideKey];
        }

        if ($side === 'previous') {
            return null;
        }

        if (isset($payload[$nameKey]) && is_string($payload[$nameKey]) && $payload[$nameKey] !== '') {
            return $payload[$nameKey];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function detailFields(array $payload): array
    {
        $fields = $payload['fields'] ?? null;

        if (! is_array($fields) || $fields === []) {
            return ['fields' => [], 'previous' => [], 'new' => []];
        }

        $previous = is_array($payload['previous'] ?? null) ? $payload['previous'] : [];
        $new = is_array($payload['new'] ?? null) ? $payload['new'] : [];

        $fieldNames = array_values(array_map(
            static fn (mixed $field): string => (string) $field,
            $fields,
        ));

        return [
            'fields' => $fieldNames,
            'previous' => array_intersect_key($previous, array_flip($fieldNames)),
            'new' => array_intersect_key($new, array_flip($fieldNames)),
        ];
    }

    /**
     * Línea de transición de estado, con las etiquetas de `enums`.
     */
    private static function statusLine(mixed $before, mixed $after): string
    {
        $label = self::label('status');
        $beforeText = self::statusValue($before);
        $afterText = self::statusValue($after);

        if ($before === null) {
            return "{$label}: {$afterText}";
        }

        return "{$label}: {$beforeText} → {$afterText}";
    }

    private static function statusValue(mixed $value): string
    {
        if ($value === null) {
            return '—';
        }

        $text = (string) $value;

        foreach (['appointment_status', 'consultation_status', 'episode_status', 'prescription_status', 'order_status', 'report_status'] as $group) {
            $key = "enums.{$group}.{$text}";

            if (Lang::has($key)) {
                return (string) __($key);
            }
        }

        return $text === '' ? '—' : $text;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function line(
        string $key,
        mixed $before,
        mixed $after,
        bool $hasBefore = true,
        array $payload = [],
    ): string {
        if (in_array($key, self::SENSITIVE_KEYS, true)) {
            return self::label($key).': '.self::SECRET_MASK;
        }

        $label = self::label($key);
        $beforeText = self::value($key, $before, $payload, 'previous');
        $afterText = self::value($key, $after, $payload, 'new');

        if (! $hasBefore) {
            return "{$label}: {$afterText}";
        }

        if ($beforeText === $afterText) {
            return "{$label}: {$afterText}";
        }

        return "{$label}: {$beforeText} → {$afterText}";
    }

    /**
     * Nombre legible del campo: etiqueta en español o el nombre técnico.
     */
    public static function label(string $key): string
    {
        foreach (['sigcm.ui.audit.fields.', 'sigcm.audit.fields.', 'sigcm.fields.'] as $prefix) {
            $candidate = $prefix.$key;

            if (Lang::has($candidate)) {
                return (string) __($candidate);
            }
        }

        return str_replace('_', ' ', $key);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function value(string $key, mixed $value, array $payload = [], ?string $side = null): string
    {
        if ($value === null) {
            return '—';
        }

        if (is_bool($value)) {
            return $value ? (string) __('sigcm.ui.audit.yes') : (string) __('sigcm.ui.audit.no');
        }

        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '—';
        }

        $text = (string) $value;

        if (isset(self::REFERENCE_KEYS[$key]) && ctype_digit($text) && $text !== '0') {
            $name = self::referenceName($key, $text, $payload, $side);

            return $name === null ? "#{$text}" : "#{$text} · {$name}";
        }

        if (in_array($key, self::STATUS_KEYS, true) && Lang::has("enums.appointment_status.{$text}")) {
            return (string) __("enums.appointment_status.{$text}");
        }

        if (self::isTimestamp($key, $text)) {
            return self::formatTimestamp($text);
        }

        return $text === '' ? '—' : $text;
    }

    /**
     * Campos de fecha/hora del detalle auditado.
     *
     * Incluye `*_at` (starts_at, signed_at, email_verified_at, deleted_at…) y
     * fecha de nacimiento. Los campos de auditoría conservan además el nombre
     * exacto por si el esquema agrega columnas sin el sufijo.
     */
    private static function isTimestamp(string $key, string $value): bool
    {
        if (in_array($key, self::EXACT_TIMESTAMP_KEYS, true)) {
            return true;
        }

        return str_ends_with($key, '_at') || str_ends_with($key, '_date');
    }

    /**
     * Fecha y hora en `d/m/Y H:i` (o `d/m/Y` para fechas puras) de La Paz.
     *
     * Acepta ISO-8601 con zona y cadenas de PostgreSQL; un valor que no se puede
     * interpretar se devuelve tal cual para no perder información.
     */
    private static function formatTimestamp(string $value): string
    {
        $hasTime = preg_match('/\d{2}:\d{2}/', $value) === 1 || str_contains($value, 'T');

        try {
            $moment = CarbonImmutable::parse($value, self::timezone())->setTimezone(self::timezone());
        } catch (Throwable) {
            return $value;
        }

        return $moment->format($hasTime ? self::DATE_TIME_FORMAT : self::DATE_FORMAT);
    }

    private static function timezone(): string
    {
        return (string) config('app.timezone', 'America/La_Paz');
    }
}

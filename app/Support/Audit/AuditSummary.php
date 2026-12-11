<?php

declare(strict_types=1);

namespace App\Support\Audit;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Lang;
use Throwable;

/**
 * Traduce `audit_events.changed_fields` a líneas legibles «campo: antes → después».
 *
 * Unifica las formas que dejan los triggers de PostgreSQL (campos planos,
 * `{fields, previous, new}`, `{previous_status, new_status}` y eventos de
 * exportación) ocultando claves sensibles y usando `sigcm.fields.*` / `enums.*`.
 */
final class AuditSummary
{
    public const string DATE_FORMAT = 'd/m/Y';

    public const string DATE_TIME_FORMAT = 'd/m/Y H:i';

    private const string SECRET_MASK = '••••';

    /** @var list<string> */
    private const array OMITTED_KEYS = [
        'db_user',
        'fields',
        'previous',
        'new',
        'previous_status',
        'new_status',
        'registered_by_user_id',
        'registered_by_name',
        'on_behalf_of_doctor',
    ];

    /** @var list<string> */
    private const array SENSITIVE_KEYS = [
        'password',
        'remember_token',
        'password_confirmation',
        'token',
        'app_authentication_secret',
        'app_authentication_recovery_codes',
    ];

    /** @var list<string> */
    private const array STATUS_KEYS = ['status', 'previous_status', 'new_status'];

    /** @var list<string> */
    private const array EXACT_TIMESTAMP_KEYS = ['occurred_at', 'recorded_at', 'observed_at'];

    /** @var list<string> */
    private const array STATUS_ENUM_GROUPS = [
        'appointment_status',
        'consultation_status',
        'episode_status',
        'follow_up_status',
        'prescription_status',
        'order_status',
        'report_status',
    ];

    /** @var array<string, string> */
    private const array REFERENCE_KEYS = [
        'user_id' => 'user_name',
        'doctor_id' => 'doctor_name',
        'patient_id' => 'patient_name',
        'role_id' => 'role_name',
        'permission_id' => 'permission_name',
    ];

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

        if (isset($payload['exported_entity']) && array_key_exists('row_count', $payload) && ! isset($payload['fields'])) {
            $rows = (int) $payload['row_count'];

            return [(string) __('sigcm.ui.audit.export_line', [
                'entity' => self::entityLabel((string) $payload['exported_entity']),
                'rows' => $rows,
                'rows_label' => trans_choice('sigcm.ui.audit.export_rows', $rows, ['count' => $rows]),
            ])];
        }

        $lines = [];
        $detail = self::detailFields($payload);

        foreach ($detail['fields'] as $field) {
            $hasBefore = array_key_exists($field, $detail['previous']);

            $lines[] = self::line(
                $field,
                $hasBefore ? $detail['previous'][$field] : null,
                $detail['new'][$field] ?? null,
                $hasBefore,
                $payload,
            );
        }

        $previousStatus = $payload['previous_status'] ?? null;
        $newStatus = $payload['new_status'] ?? null;

        if (filled($previousStatus) || filled($newStatus)) {
            $lines[] = self::formatTransition(
                self::label('status'),
                self::statusValue($previousStatus),
                self::statusValue($newStatus),
                $previousStatus !== null,
            );
        }

        $registeredByName = $payload['registered_by_name'] ?? null;
        $onBehalfOfDoctor = $payload['on_behalf_of_doctor'] ?? null;

        if (is_string($registeredByName) && $registeredByName !== '' && is_string($onBehalfOfDoctor) && $onBehalfOfDoctor !== '') {
            $lines[] = (string) __('sigcm.consultation.registered_on_behalf', [
                'actor' => $registeredByName,
                'doctor' => $onBehalfOfDoctor,
            ]);
        }

        foreach ($payload as $key => $value) {
            $key = (string) $key;

            if (in_array($key, self::OMITTED_KEYS, true) || in_array($key, self::REFERENCE_KEYS, true)) {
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
     * Nombre legible de una tabla auditada; cae al nombre crudo si no hay clave.
     */
    public static function entityLabel(string $entity): string
    {
        foreach (["sigcm.ui.audit.export_entities.{$entity}", "sigcm.audit.entities.{$entity}"] as $key) {
            if (Lang::has($key)) {
                return (string) __($key);
            }
        }

        return $entity;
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
     * @param  array<string, mixed>  $payload
     * @return array{fields: list<string>, previous: array<string, mixed>, new: array<string, mixed>}
     */
    private static function detailFields(array $payload): array
    {
        $fields = $payload['fields'] ?? null;

        if (! is_array($fields) || $fields === []) {
            return ['fields' => [], 'previous' => [], 'new' => []];
        }

        $fieldNames = array_values(array_map(static fn (mixed $field): string => (string) $field, $fields));
        $allowed = array_flip($fieldNames);

        return [
            'fields' => $fieldNames,
            'previous' => is_array($payload['previous'] ?? null) ? array_intersect_key($payload['previous'], $allowed) : [],
            'new' => is_array($payload['new'] ?? null) ? array_intersect_key($payload['new'], $allowed) : [],
        ];
    }

    private static function formatTransition(string $label, string $beforeText, string $afterText, bool $hasBefore): string
    {
        return (! $hasBefore || $beforeText === $afterText)
            ? "{$label}: {$afterText}"
            : "{$label}: {$beforeText} → {$afterText}";
    }

    private static function statusValue(mixed $value): string
    {
        if ($value === null || (string) $value === '') {
            return '—';
        }

        $text = (string) $value;

        foreach (self::STATUS_ENUM_GROUPS as $group) {
            $key = "enums.{$group}.{$text}";

            if (Lang::has($key)) {
                return (string) __($key);
            }
        }

        return $text;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function line(string $key, mixed $before, mixed $after, bool $hasBefore = true, array $payload = []): string
    {
        $label = self::label($key);

        if (in_array($key, self::SENSITIVE_KEYS, true)) {
            return "{$label}: ".self::SECRET_MASK;
        }

        return self::formatTransition(
            $label,
            self::value($key, $before, $payload, 'previous'),
            self::value($key, $after, $payload, 'new'),
            $hasBefore,
        );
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
            return (string) __($value ? 'sigcm.ui.audit.yes' : 'sigcm.ui.audit.no');
        }

        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '—';
        }

        $text = (string) $value;

        if (isset(self::REFERENCE_KEYS[$key]) && ctype_digit($text) && $text !== '0') {
            $nameKey = self::REFERENCE_KEYS[$key];
            $candidate = $payload[$side === 'previous' ? "previous_{$nameKey}" : $nameKey] ?? null;

            return is_string($candidate) && $candidate !== '' ? "#{$text} · {$candidate}" : "#{$text}";
        }

        if (in_array($key, self::STATUS_KEYS, true)) {
            return self::statusValue($text);
        }

        if (self::isTimestamp($key)) {
            return self::formatTimestamp($text);
        }

        return $text === '' ? '—' : $text;
    }

    private static function isTimestamp(string $key): bool
    {
        return in_array($key, self::EXACT_TIMESTAMP_KEYS, true)
            || str_ends_with($key, '_at')
            || str_ends_with($key, '_date')
            || str_ends_with($key, '_start')
            || str_ends_with($key, '_end');
    }

    private static function formatTimestamp(string $value): string
    {
        $hasTime = preg_match('/\d{2}:\d{2}/', $value) === 1 || str_contains($value, 'T');
        $timezone = (string) config('app.timezone', 'America/La_Paz');

        try {
            $moment = CarbonImmutable::parse($value, $timezone)->setTimezone($timezone);
        } catch (Throwable) {
            return $value;
        }

        return $moment->format($hasTime ? self::DATE_TIME_FORMAT : self::DATE_FORMAT);
    }
}

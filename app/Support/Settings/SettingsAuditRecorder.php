<?php

declare(strict_types=1);

namespace App\Support\Settings;

use App\Models\AuditEvent;
use App\Support\Audit\AuditActorSession;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Events\SavingSettings;
use Spatie\LaravelSettings\Settings;

/**
 * Deja en `audit_events` cada cambio de ajustes: quién, cuándo y el valor
 * anterior y nuevo de cada propiedad modificada (#35).
 *
 * Usa el modelo `AuditEvent` y la sesión de actor de la aplicación
 * ({@see AuditActorSession}), igual que el resto de la
 * bitácora; no toca los triggers de PostgreSQL porque `settings` no es una
 * tabla clínica auditada por el motor.
 *
 * Contrato del evento (lo consume la bitácora legible):
 * - `entity_name`: `settings`.
 * - `entity_id`: id de la fila del grupo en `settings` (0 si no aplica).
 * - `operation`: `UPDATE`.
 * - `changed_fields`: `{group, fields: [...], previous: {...}, new: {...}}`,
 *   la misma forma que ya entiende `AuditSummary`.
 */
final class SettingsAuditRecorder
{
    public const array TRACKED = [
        'agenda',
        'security',
        'notifications',
        'brand',
        'patients',
    ];

    public static function record(SavingSettings $event): void
    {
        $group = $event->settings::group();

        if (! in_array($group, self::TRACKED, true)) {
            return;
        }

        $previous = self::normalize($event->originalValues);
        $new = self::normalize($event->properties);

        $fields = [];

        foreach ($new as $name => $value) {
            if (! array_key_exists($name, $previous) || ! self::sameValue($previous[$name], $value)) {
                $fields[] = $name;
            }
        }

        if ($fields === []) {
            return;
        }

        AuditEvent::query()->create([
            'actor_user_id' => auth()->id(),
            'entity_name' => 'settings',
            'entity_id' => self::groupId($group),
            'operation' => 'UPDATE',
            'changed_fields' => [
                'group' => $group,
                'fields' => $fields,
                'previous' => array_intersect_key($previous, array_flip($fields)),
                'new' => array_intersect_key($new, array_flip($fields)),
            ],
            'occurred_at' => now(),
        ]);
    }

    /**
     * @param  Collection<string, mixed>|null  $values
     * @return array<string, mixed>
     */
    private static function normalize(?Collection $values): array
    {
        if ($values === null) {
            return [];
        }

        return $values
            ->map(static fn (mixed $value): mixed => self::scalarize($value))
            ->all();
    }

    private static function scalarize(mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('c');
        }

        if (is_array($value)) {
            return array_map(static fn (mixed $item): mixed => self::scalarize($item), $value);
        }

        return $value;
    }

    private static function sameValue(mixed $before, mixed $after): bool
    {
        return json_encode($before) === json_encode($after);
    }

    private static function groupId(string $group): int
    {
        return (int) DB::table('settings')
            ->where('group', $group)
            ->min('id');
    }
}

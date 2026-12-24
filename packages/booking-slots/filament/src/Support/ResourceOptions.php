<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Opciones de "recurso" y "ámbito" para las pantallas genéricas.
 *
 * Las tablas del paquete guardan `resource_type`/`resource_id` y `scope_type`/`scope_id`
 * (morphs). Qué tipos existen y de dónde salen sus opciones lo decide la app en
 * `config('booking-slots.resource_options')` y `config('booking-slots.scope_options')`:
 *
 *   'resource_options' => [
 *       'doctor' => ['model' => App\Models\Doctor::class, 'label' => 'full_name', 'search' => ['first_names', 'last_names']],
 *   ],
 *
 * Sin configuración, las pantallas piden el identificador a mano (TextInput): el paquete no
 * conoce los modelos de la app y no debe adivinarlos.
 */
final class ResourceOptions
{
    /**
     * @return array<string, array{model?: class-string, label?: string, search?: array<string>}>
     */
    public static function resourceTypes(): array
    {
        /** @var array<string, array{model?: class-string, label?: string, search?: array<string>}> */
        return (array) config('booking-slots.resource_options', []);
    }

    /**
     * @return array<string, array{model?: class-string, label?: string, search?: array<string>}>
     */
    public static function scopeTypes(): array
    {
        /** @var array<string, array{model?: class-string, label?: string, search?: array<string>}> */
        return (array) config('booking-slots.scope_options', []);
    }

    /**
     * @return array<string, array{model?: class-string, label?: string, search?: array<string>}>
     */
    public static function serviceTypes(): array
    {
        /** @var array<string, array{model?: class-string, label?: string, search?: array<string>}> */
        return (array) config('booking-slots.service_options', []);
    }

    /** @return array<string, string> */
    /**
     * @param  array<string, array{model?: class-string, label?: string, search?: array<string>}>  $types
     * @return array<string, string>
     */
    public static function typeOptions(array $types): array
    {
        $options = [];

        foreach ($types as $key => $configuration) {
            $options[$key] = ucfirst(str_replace(['_', '-'], ' ', (string) $key));
        }

        return $options;
    }

    /** @param array<string, array{model?: class-string, label?: string, search?: array<string>}> $types */
    public static function hasModel(array $types, ?string $type): bool
    {
        $model = $types[$type ?? '']['model'] ?? null;

        return is_string($model) && class_exists($model);
    }

    /**
     * @param  array<string, array{model?: class-string, label?: string, search?: array<string>}>  $types
     * @return array<int|string, string>
     */
    public static function options(array $types, ?string $type, int $limit = 50): array
    {
        $query = self::query($types, $type);

        if ($query === null) {
            return [];
        }

        return $query
            ->limit($limit)
            ->get()
            ->mapWithKeys(fn (Model $record): array => [$record->getKey() => self::label($types, $type, $record)])
            ->all();
    }

    /**
     * @param  array<string, array{model?: class-string, label?: string, search?: array<string>}>  $types
     * @return array<int|string, string>
     */
    public static function search(array $types, ?string $type, ?string $search = null, int $limit = 50): array
    {
        $query = self::query($types, $type);

        if ($query === null) {
            return [];
        }

        $search = trim((string) $search);

        if ($search !== '') {
            $query->where(static function (Builder $query) use ($types, $type, $search): void {
                foreach (self::searchColumns($types, $type) as $column) {
                    $query->orWhere($column, 'like', "%{$search}%");
                }
            });
        }

        return $query
            ->limit($limit)
            ->get()
            ->mapWithKeys(fn (Model $record): array => [$record->getKey() => self::label($types, $type, $record)])
            ->all();
    }

    /** @param array<string, array{model?: class-string, label?: string, search?: array<string>}> $types */
    public static function labelForId(array $types, ?string $type, int|string|null $id): ?string
    {
        if ($id === null) {
            return null;
        }

        $query = self::query($types, $type);

        $record = $query?->whereKey($id)->first();

        return $record instanceof Model ? self::label($types, $type, $record) : (string) $id;
    }

    /**
     * @param  array<string, array{model?: class-string, label?: string, search?: array<string>}>  $types
     * @return Builder<Model>|null
     */
    private static function query(array $types, ?string $type): ?Builder
    {
        $model = $types[$type ?? '']['model'] ?? null;

        if (! is_string($model) || ! class_exists($model)) {
            return null;
        }

        return $model::query();
    }

    /**
     * @param  array<string, array{model?: class-string, label?: string, search?: array<string>}>  $types
     * @return list<string>
     */
    private static function searchColumns(array $types, ?string $type): array
    {
        $configured = $types[$type ?? '']['search'] ?? null;

        if (is_array($configured) && $configured !== []) {
            return array_values(array_map('strval', $configured));
        }

        return ['id'];
    }

    /** @param array<string, array{model?: class-string, label?: string, search?: array<string>}> $types */
    private static function label(array $types, ?string $type, Model $record): string
    {
        $attribute = $types[$type ?? '']['label'] ?? null;

        if (is_string($attribute) && $attribute !== '') {
            $value = data_get($record, $attribute);

            if (is_scalar($value) && (string) $value !== '') {
                return (string) $value;
            }
        }

        return (string) $record->getKey();
    }
}

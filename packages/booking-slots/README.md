# booking-slots (monorepo, privado)

| Paquete | Composer | Namespace | Qué es |
|---|---|---|---|
| `packages/core` | `booking-slots/core` | `BookingSlots\Core` | Motor de slots en PHP puro (carbon, psr/clock) |
| `packages/filament` | `booking-slots/filament` | `BookingSlots\Filament` | Plugin Filament v5: `BookingSlotsPlugin`, `SlotPicker`, CRUD opcional |
| `packages/filament-kit` | `booking-slots/filament-kit` | `BookingSlots\FilamentKit` | Kit de UI (esqueleto) |

Estado: `booking-slots/core` 0.1 y `booking-slots/filament` **0.1.0** (ver cada `CHANGELOG.md`).

## Cómo se usan

Cada app agrega un repositorio `path` con `symlink: true` a `packages/*` y exige `@dev`
mientras no exista el canal definitivo (issue #61 de sigcm):

```json
"repositories": [
    { "type": "path", "url": "../booking-slots/packages/core", "options": { "symlink": true } },
    { "type": "path", "url": "../booking-slots/packages/filament", "options": { "symlink": true } }
],
"require": {
    "booking-slots/core": "^0.1@dev",
    "booking-slots/filament": "^0.1@dev"
}
```

El plugin no conoce los modelos de la app. Se integra con cuatro contratos del core
(`ScheduleProvider`, `HolidayProvider`, `OccupancyProvider`, `ConflictDetector`) y con la
configuración del panel (`BookingSlotsPlugin`). Ver `packages/filament/README.md`.

Las tablas genéricas del plugin (`booking_slots_schedules`, `booking_slots_exceptions`,
`booking_slots_service_durations`) son **opcionales**: una app con sus propias tablas no las
publica y aporta solo los adaptadores.

## Desarrollo local

Cada paquete es independiente: su propio `composer.json`, `vendor/`, pruebas, Pint y PHPStan.

```bash
cd packages/filament
composer install
composer test       # Pest + Testbench + Livewire
composer analyse    # Larastan nivel 8
composer lint       # Pint
```

Matriz de CI por paquete (PHP 8.3/8.4 × Laravel 12/13 × Filament ^5.12) en
`packages/filament/.github/workflows/tests.yml`.

## Distribución (pendiente, issue #61 de sigcm)

Split de solo lectura (splitsh-lite) a repos VCS privados o Private Packagist/Satis.

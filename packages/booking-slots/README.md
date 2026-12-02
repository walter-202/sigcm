# booking-slots (monorepo, privado)

| Paquete | Composer | Namespace | Qué es |
|---|---|---|---|
| `packages/core` | `booking-slots/core` | `BookingSlots\Core` | Motor de slots en PHP puro (carbon, psr/clock) |
| `packages/filament` | `booking-slots/filament` | `BookingSlots\Filament` | Plugin Filament v5: `BookingSlotsPlugin`, `SlotPicker` |
| `packages/filament-kit` | `booking-slots/filament-kit` | `BookingSlots\FilamentKit` | Kit de UI (esqueleto) |

Desarrollo local: cada app agrega un repositorio `path` con `symlink: true` a `packages/*` y exige `@dev`.
Distribución (pendiente, issue #61 de sigcm): split de solo lectura (splitsh-lite) a repos VCS privados o Private Packagist/Satis.

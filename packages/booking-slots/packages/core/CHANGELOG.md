# Changelog

Formato [Keep a Changelog](https://keepachangelog.com/es-ES/1.1.0/), versionado [SemVer](https://semver.org/lang/es/).

## [Unreleased]

### Added
- Motor de disponibilidad puro (`AvailabilityEngine`) con capacidad por slot, feriados por rango, cierres parciales y atenciones extra.
- `SlotFinder` (slots, available, nextAvailable, assertBookable) y `BookingGuard` (reserva con detección de conflicto del almacenamiento).
- Contratos `ScheduleProvider`, `HolidayProvider`, `OccupancyProvider`, `ConflictDetector`.
- Dobles de prueba en `BookingSlots\Core\Testing`.

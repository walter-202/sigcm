# Changelog

Formato [Keep a Changelog](https://keepachangelog.com/es-ES/1.1.0/), versionado [SemVer](https://semver.org/lang/es/).

## [Unreleased]

### Added
- `BookingSlotsPlugin` (Filament v5) con `defaultSlotDuration()`, `allowedDurations()`, `timezone()`, `minLeadMinutes()` y `tenantResolver()`; todos aceptan closures.
- Campo `SlotPicker` (extiende `ToggleButtons`): slots del día, ocupados/pasados deshabilitados y rechazados en validación, guarda inicio UTC.
- Config publicable, traducciones es/en, migración opcional de tablas genéricas, comando `booking-slots:install`.

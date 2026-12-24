# Changelog

Formato [Keep a Changelog](https://keepachangelog.com/es-ES/1.1.0/), versionado [SemVer](https://semver.org/lang/es/).

## [0.1.0] - 2026-12-02

Primera versión usable por sigcm y por otra app sobre `booking-slots/core`.

### Added

- `BookingSlotsPlugin` (Filament v5) con `defaultSlotDuration()`, `allowedDurations()`,
  `timezone()`, `minLeadMinutes()` y `tenantResolver()`; todos aceptan closures.
- Recursos opcionales registrables desde el panel: `schedules()`, `holidays()` y
  `serviceDurations()`, con `Schemas` y `Tables` de Filament v5, textos es/en y respeto de la
  policy del modelo cuando la app registra una.
- Migración publicable y **opcional** con tablas genéricas: horarios semanales por recurso y
  ámbito, excepciones/feriados por día o rango de fechas, y duración por servicio.
- Modelos Eloquent `ResourceSchedule`, `ScheduleException` y `ServiceDuration`, y providers
  Eloquent `EloquentScheduleProvider` / `EloquentHolidayProvider` (enlazados por defecto, la app
  los sustituye por los suyos).
- Campo `SlotPicker`: fecha + grilla de slots del día, ocupados y pasados deshabilitados,
  validación en el servidor con `AvailableSlotRule`, sugerencias de los próximos horarios libres
  con `SlotFinder`, zona y tenant del plugin, navegación por teclado, roles ARIA y diseño
  responsive.
- Duración del turno con orden servicio > recurso > plugin y `durationService()`.
- Traducciones completas en español e inglés (`booking-slots::booking.*`).
- Configuración publicable y documentada, incluidos los tipos polimórficos opcionales de los
  CRUD (`resource_options`, `scope_options`, `service_options`).
- Comando `booking-slots:install`: publica configuración, vistas, traducciones y migraciones, e
  imprime los contratos que debe enlazar la app.
- Hoja de estilos propia del campo, registrada como asset de Filament.
- Pruebas con Pest 4, orchestra/testbench y Livewire (campo, providers, recursos y comando) y
  análisis con Larastan nivel 8. Matriz de CI PHP 8.3/8.4 × Laravel 12/13 × Filament ^5.12.

### Changed

- `SlotPicker` ya no extiende `ToggleButtons`: es un campo propio (`Field` +
  `HasEmbeddedView`) porque necesita selector de fecha, grilla accesible y sugerencias.
- La regla de validación pasó de closure a `SlotPicker\AvailableSlotRule`, reutilizable y
  testeable por separado.
- La migración genérica se renombró a `booking_slots_*` para no colisionar con tablas de las
  apps (`doctor_schedules`, `schedule_exceptions`).

### Removed

- Tablas `scheduling_rules` / `scheduling_exceptions` del borrador anterior, reemplazadas por
  las `booking_slots_*` (nunca se publicaron en una app).

## [Unreleased]

Sin cambios.

# booking-slots/filament

Plugin de **Filament v5** para agenda y selección de turnos, sobre `booking-slots/core`.
No conoce los modelos de la aplicación: los horarios, la ocupación y los conflictos entran por
contratos, y las tablas genéricas son opcionales.

Requiere PHP 8.3+, Laravel 12 o 13, Filament ^5.12.1.

## Uso en SIGCM

El plugin está en las dependencias de desarrollo de SIGCM. La suite se ejecuta
con `composer test:packages` desde la raíz, con el núcleo local y las versiones
de Filament y Testbench fijadas por el proyecto. Testbench genera su clave
en memoria al arrancar. Las tablas del ejemplo solo se crean en SQLite temporal.
La agenda de SIGCM conserva sus propios formularios y permisos.

## Instalación

```bash
composer require booking-slots/filament
php artisan booking-slots:install      # configuración, vistas, traducciones y migraciones opcionales
```

El comando publica la configuración y las migraciones y pregunta si se deben ejecutar.
Si la app ya tiene tablas de horarios y feriados, registra los adaptadores propios
y omite el comando de instalación.

## Registro en el panel

```php
use BookingSlots\Filament\BookingSlotsPlugin;

->plugin(
    BookingSlotsPlugin::make()
        ->defaultSlotDuration(30)                 // último valor de la cadena de duración
        ->allowedDurations([30, 45])              // opcional; el motor valida con DurationResolver
        ->timezone(fn () => Filament::getTenant()?->timezone ?? 'America/La_Paz')
        ->minLeadMinutes(15)                      // anticipación mínima
        ->tenantResolver(fn () => Filament::getTenant()?->getKey()),
)
```

Todos los valores aceptan closures y se evalúan en el momento de usarse, así que una app
multi-sede puede resolver zona, sede y duración por usuario o por tenant.

### Recursos opcionales

El CRUD del paquete es opcional; una app con sus propias pantallas no los registra y usa solo
el campo.

```php
BookingSlotsPlugin::make()
    ->schedules()          // horarios semanales por recurso y ámbito
    ->holidays()           // feriados, ausencias, cierres parciales y atenciones extra
    ->serviceDurations();  // duración por servicio
```

Los tres recursos usan Filament v5 (`Schemas` + `Tables`), textos en es/en y respetan la
policy del modelo si la app registra una. Los grupos de navegación se pueden cambiar con
`ScheduleResource::navigationGroup()`.

## Adaptadores que pone cada app

El paquete trae implementaciones Eloquent de `ScheduleProvider` y `HolidayProvider` sobre las
tablas genéricas, y las enlaza si la app no enlaza las suyas. `OccupancyProvider` y
`ConflictDetector` son siempre de la app: solo ella sabe qué estados ocupan la agenda y cómo
traducir el error del `EXCLUDE` de PostgreSQL.

```php
// AppServiceProvider::register()
$this->app->bind(ScheduleProvider::class, EloquentDoctorSchedules::class);   // tabla propia
$this->app->bind(HolidayProvider::class, EloquentHolidays::class);           // tabla propia
$this->app->bind(OccupancyProvider::class, AppointmentOccupancy::class);     // citas activas
$this->app->bind(ConflictDetector::class, PostgresExclusionViolation::class); // 23P01 / P0001
```

Con las tablas del paquete no hace falta enlazar nada: `ScheduleProvider` y `HolidayProvider`
ya vienen resueltos y los modelos se pueden sustituir con `booking-slots.models`.

## Modelos y tablas genéricas

La migración publicable crea tres tablas, todas opcionales:

| Tabla | Para qué |
|---|---|
| `booking_slots_schedules` | Horario semanal por `resource` (médico, servicio, sala) y `scope` (sede, clínica), con vigencia y duración del slot. |
| `booking_slots_exceptions` | Feriado, ausencia, cierre parcial o atención extra, por día o rango de fechas. |
| `booking_slots_service_durations` | Duración del turno por servicio. |

Los modelos son `BookingSlots\Filament\Models\ResourceSchedule`, `ScheduleException` y
`ServiceDuration`. Si la app los extiende, se apuntan en `config('booking-slots.models')`.

## Campo `SlotPicker`

Selector de fecha + grilla de slots del día. Guarda el inicio del turno en **UTC** (ISO 8601,
la clave de `Slot::key()`), que es lo mismo que calcula el motor y lo que espera una columna
`timestamptz`.

```php
use BookingSlots\Filament\Forms\Components\SlotPicker;
use Filament\Schemas\Components\Utilities\Get;

SlotPicker::make('starts_at')
    ->resource(fn (Get $get) => $get('doctor_id'))
    ->dateField('date')                                   // campo hermano con la fecha
    ->durationService(fn (Get $get) => $get('service_id')) // servicio > recurso > plugin
    ->ignoreBooking(fn (?Appointment $record) => $record?->getKey())
    ->suggestions(limit: 3, maxDays: 14);
```

- Sin `dateField()` se puede fijar la fecha con `->date('2027-01-11')` o con una closure.
- `->duration(45)` fuerza la duración; `->durationService()` la resuelve del servicio.
- `->scope($sedeId)` fija el ámbito; sin él se usa el `tenantResolver` del plugin.
- `->withoutSuggestions()` desactiva el aviso de próximos horarios.

Qué hace:

1. Muestra los slots de la fecha con la zona del plugin (`SlotPicker::getSlots()`).
2. Deshabilita los ocupados y los pasados, y los explica en el `aria-label` («ocupado», «pasado»).
3. **Valida en el servidor** con `AvailableSlotRule`: un valor manipulado, un slot ocupado o uno
   fuera de la agenda se rechaza con `SlotNotAvailable`, cuyo mensaje incluye los próximos
   horarios libres.
4. Si la fecha no tiene slots o falta el recurso, lo dice en lugar de mostrar una grilla vacía.
5. Es navegable con teclado (flechas, Home/End), usa `role="radiogroup"`/`radio` y un solo
   `tabindex` por grilla; la grilla es responsive (`auto-fill`).

## Duración del turno

El orden es **servicio > recurso > plugin** (`->defaultSlotDuration()` o
`booking-slots.default_slot_duration`). Para que el campo lea la duración del servicio, el
modelo del servicio debe exponer `duration_minutes` o `minutes`, y se configura
`booking-slots.service_model` o se pasa el modelo con `durationService()`.

`DurationResolver` del core valida la duración contra `allowedDurations()` y lanza
`InvalidSlotDuration` si no está permitida.

## Configuración

`config/booking-slots.php` está comentado línea por línea. Lo importante:

| Clave | Uso |
|---|---|
| `default_slot_duration` | Duración de respaldo (min). |
| `allowed_durations` | Duraciones válidas; vacío = cualquiera. |
| `timezone` | Zona de la agenda; por panel use `->timezone()`. |
| `min_lead_minutes` | Anticipación mínima para reservar. |
| `next_available` | Cuántas sugerencias y hasta cuántos días buscar. |
| `service_model` | Modelo del servicio para resolver la duración. |
| `models` | Modelos de las tablas genéricas (subclases de la app). |
| `resource_options` / `scope_options` / `service_options` | Tipos polimórficos y cómo mostrar sus opciones en los CRUD. |
| `resources` | Activa o apaga los recursos para todas las apps. |

### Tipos polimórficos en los CRUD

Las pantallas de horarios y feriados guardan `resource_type`/`resource_id` y
`scope_type`/`scope_id`. Sin configuración piden el id a mano; con configuración muestran un
`Select` con búsqueda:

```php
'resource_options' => [
    'doctor' => [
        'model' => App\Models\Doctor::class,
        'label' => 'full_name',
        'search' => ['first_names', 'last_names', 'professional_license'],
    ],
],
'scope_options' => [
    'site' => ['model' => App\Models\Site::class, 'label' => 'name'],
],
'service_options' => [
    'service' => ['model' => App\Models\Service::class, 'label' => 'name'],
],
```

## Integración en sigcm (ejemplo)

sigcm ya tiene sus tablas (`doctor_schedules`, `schedule_exceptions`), así que no publica las
del paquete: enlaza adaptadores y solo usa el campo.

```php
// AppServiceProvider
$this->app->bind(ScheduleProvider::class, DoctorScheduleProvider::class);
$this->app->bind(HolidayProvider::class, ScheduleExceptionProvider::class);
$this->app->bind(OccupancyProvider::class, AppointmentOccupancy::class);
$this->app->bind(ConflictDetector::class, PostgresExclusionViolation::class);

// AdminPanelProvider
BookingSlotsPlugin::make()
    ->defaultSlotDuration(fn () => Setting::get('slot_minutes', 30))
    ->allowedDurations(fn () => Setting::get('allowed_durations', [30, 45]))
    ->timezone('America/La_Paz')
    ->tenantResolver(fn () => Filament::getTenant()?->getKey());
```

```php
// AppointmentForm
SlotPicker::make('starts_at')
    ->resource(fn (Get $get) => $get('doctor_id'))
    ->dateField('date')
    ->durationService(fn (Get $get) => $get('service_id'))
    ->ignoreBooking(fn (?Appointment $record) => $record?->getKey());
```

Al guardar, la app sigue usando `BookingGuard::book($query, $start, fn () => DB::transaction(...))`
para que la carrera entre dos recepcionistas se detecte con el `EXCLUDE` y se ofrezcan las
sugerencias del motor.

## Pruebas

```bash
composer test      # Pest 4 + Testbench + Livewire
composer analyse   # Larastan nivel 8
composer lint      # Pint
```

La matriz de CI del paquete cubre PHP 8.3/8.4 × Laravel 12/13 × Filament ^5.12
(`.github/workflows/tests.yml`).

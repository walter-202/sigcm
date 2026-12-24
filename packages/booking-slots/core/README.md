# booking-slots/core

Motor de turnos/slots en **PHP puro** (sin Laravel ni Filament). Lo usan sigcm (médico + sede), clinic (servicio + clínica + asientos) y cualquier sistema futuro.

## Conceptos
- **resource**: quién atiende (médico, servicio, sala). `int|string`.
- **scope**: dónde (sede, clínica, tenant). `int|string|null`.
- **capacity**: turnos simultáneos por slot (1 en sigcm; `available_seats` en clinic).
- Todo se calcula en UTC; la zona horaria solo entra al convertir fecha/hora local.

## Uso
```php
$finder = new SlotFinder($scheduleProvider, $holidayProvider, $occupancyProvider, $clock);
$slots  = $finder->available(new AvailabilityQuery(resourceId: 7, scopeId: 1, date: '2027-01-11', durationMinutes: 30, timezone: 'America/La_Paz'));

$guard = new BookingGuard($finder, $conflictDetector);
$cita  = $guard->book($query, $start, fn (Slot $slot) => DB::transaction(fn () => Appointment::create([...])));
// El callback abre su propia transacción: si la base rechaza, ya está revertida y se pueden calcular sugerencias.
```

Cada app implementa los 4 contratos sobre sus tablas. Las garantías de integridad (EXCLUDE gist, triggers) siguen en la base de cada app; el `ConflictDetector` traduce su error a `SlotNotAvailable`.

## Calidad
`composer test` (Pest), `composer analyse` (PHPStan max), `composer lint` (Pint).

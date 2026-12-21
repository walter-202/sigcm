# SIGCM — Sistema Integral de Gestión de Consultas Médicas

SIGCM es una aplicación clínica ambulatoria construida con **Laravel 13**, **Filament 5**, **Livewire 4** y **PostgreSQL 17**. Integra reglas de integridad referencial, exclusión de solapes, inmutabilidad post-firma, procedimientos almacenados, auditoría automática y seguridad por roles (DCL + Spatie Shield + MFA).

## Módulos implementados

- **Pacientes y perfil longitudinal (`ViewPatient`):** búsqueda global e indexada con `unaccent`, alta rápida desde agenda con detección de duplicados, consentimiento y pestañas de citas, consultas, historia clínica, episodios, alergias, condiciones, medicación, recetas, órdenes, interconsultas, seguimientos y trazabilidad auditada.
- **Recepción y Agenda médica:** mostrador *Hoy* (`RecepcionHoy`) con check-in en un clic, calendario interactivo (`guava/calendar`), estados de cita validados en servidor y motor PG17 (incluyendo `expired`), y historial de reprogramaciones.
- **Consulta clínica guiada y signos vitales:** asistente por pasos (*Wizard*) en creación, pestañas en edición, panel lateral de antecedentes, catálogo `observation_codes` con trigger PG17 de rangos plausibles, alertas clínicas, IMC automático, diagnósticos CIE-10, firma segura con reautenticación y registro delegado ("registrado por X a nombre de Y").
- **Continuidad y documentos:** historia clínica única, episodios, planes de cuidado y seguimiento, recetas emitidas/sustituidas, órdenes/informes diagnósticos, interconsultas y vistas Blade listas para impresión (`@media print`) protegidas por sesión activa, MFA y auditoría cross-sede.
- **Multi-sede, servicios, cobros y caja:** sedes independientes con `SiteScope`/`CobrosSiteScope`, catálogo de servicios con precios vigentes por sede (`EXCLUDE gist`), cobros congelados por cita, pagos manuales y QR (`packages/cobros/*`), verificación de comprobantes, numeración correlativa bloqueada (`REC-{siteId}-…`) y caja diaria con cierre inmutable.
- **Seguridad y auditoría:** roles Shield (`super_admin`, `admin_sede`, `medico`, `recepcion`), autorización estricta en el panel (`strictAuthorization()`), MFA TOTP con códigos de recuperación y opción configurable de *Configurar más tarde*, cabeceras HTTP de seguridad (CSP, HSTS, `X-Frame-Options: DENY`), cierre por inactividad, rate limit de login por usuario+IP auditado, bitácora inmutable `audit_events` y rol PostgreSQL limitado `sigcm_app` sin DDL.

## Stack y paquetes

| Capa | Tecnología |
|---|---|
| Backend | PHP 8.3 · Laravel 13 |
| Panel y UI | Filament 5 · Livewire 4 · Tailwind CSS 4 · Vite 8 |
| Autorización | Filament Shield 4 · Spatie Permission 8 |
| Base de datos | PostgreSQL 17 (`TIMESTAMPTZ`, `EXCLUDE gist`, PL/pgSQL, DCL) |
| Paquetes locales | `packages/cobros/core`, `packages/cobros/baneco`, `packages/cobros/filament` |
| Calidad | Pest 4 (`Unit`, `Feature`, `Arch`) · Larastan nivel 5/6 · Laravel Pint · GitHub Actions |

## Estructura del repositorio

```text
clinica/
├── app/
│   ├── Actions/          # Casos de uso (Appointments, Clinical, Cobros, Users)
│   ├── Data/             # DTOs final readonly
│   ├── Domain/           # Lógica pura sin Laravel ni Filament
│   ├── Enums/            # Enums tipados (HasLabel, HasColor, HasIcon)
│   ├── Exceptions/       # Excepciones de dominio traducidas
│   ├── Filament/         # Panel /admin (Resources, Pages, Clusters, Widgets)
│   ├── Http/Middleware/  # Cabeceras, inactividad, MFA, actor de auditoría
│   ├── Models/           # Eloquent + Scopes multi-sede
│   ├── Policies/         # Políticas RBAC compatibles con Shield
│   ├── Queries/          # Lecturas para tablas, widgets y laboratorio DCL
│   ├── Settings/         # Ajustes con spatie/laravel-settings
│   └── Support/          # Utilidades (Audit, Clinical, Cobros, Database, Security, Settings, Sites)
├── packages/cobros/      # Paquetes reutilizables agnósticos a la app (core, baneco, filament)
├── sql/                  # DDL base (01), triggers/SPs/vistas/DCL (02) y rol sigcm_app (03)
├── database/             # Migraciones incrementales, settings, factories y seeders
├── docs/                 # Arquitectura, producto y runbook operativo
└── tests/                # Suites Unit, Feature y Arch sobre PostgreSQL 17
```

## Credenciales demo y arranque local

Las cuentas de demostración solo se siembran en `APP_ENV=local` o `testing` (`DatabaseSeeder` y `DemoMultisedeSeeder`); consulta esos seeders para las claves locales de prueba:

| Rol | Sede | Correo |
|---|---|---|
| `super_admin` | Todas | `admin@sigcm.local` |
| `medico` | Sede Central | `medico@sigcm.local` |
| `recepcion` | Sede Central | `recepcion@sigcm.local` |
| `medico` | Sede Norte | `medico.norte@sigcm.local` |
| `recepcion` | Sede Norte | `recepcion.norte@sigcm.local` |

Para crear el administrador inicial en producción sin contraseñas fijas en el código ni en la línea de comandos, define `ADMIN_EMAIL` y `ADMIN_PASSWORD` en el entorno y ejecuta:

```bash
php artisan sigcm:create-admin
```

```bash
cp .env.example .env
composer install
php artisan key:generate
php artisan migrate --force
php artisan db:seed --force
npm ci --ignore-scripts && npm run build
```

> **MFA en local:** `super_admin` y `medico` requieren MFA por defecto, pero la pantalla inicial ofrece **Configurar más tarde** por sesión mientras `SecuritySettings::$allow_mfa_deferral` esté activo. En producción puede desactivarse desde **Configuración → Seguridad y firma**.

## Pruebas

La suite usa **PostgreSQL 17 real** contra una base cuyo nombre termina en `_test` (`tests/TestCase.php` aborta si apunta a una base real).

```bash
createdb db_sigcm_test
DB_DATABASE=db_sigcm_test php artisan migrate --force
DB_DATABASE=db_sigcm_test php artisan db:seed --force

vendor/bin/pint --test
vendor/bin/phpstan analyse --no-progress
php artisan test --compact                       # Unit + Feature + Arch
php artisan test --compact --filter=NombreDelTest # prueba filtrada
php artisan test --compact tests/Arch            # Reglas arquitectónicas
```

En GitHub Actions (`.github/workflows/ci.yml`) corren tres jobs en paralelo:
1. **`calidad`**: Pint, Larastan, Pest (`Unit` + `Feature` + `Arch`), verificación del rol `sigcm_app` sin DDL y `composer audit` bloqueante en vulnerabilidades `critical`.
2. **`paquetes-cobros`**: Larastan nivel 6 y PHPUnit independientes para `packages/cobros/core` y `packages/cobros/baneco`.
3. **`frontend`**: `npm ci --ignore-scripts` y `npm run build`.

## Operación y despliegue

Consulta la guía operativa en [docs/operacion/despliegue-y-seguridad.md](docs/operacion/despliegue-y-seguridad.md) para variables obligatorias de producción, TLS hacia PostgreSQL (`DB_SSLMODE=require`), rol `sigcm_app` sin DDL, modos del contenedor (`web`, `worker`, `scheduler`), respaldo y restauración.

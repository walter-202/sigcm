<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.3. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain—don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.
- Activate the `deploying-to-cloud` skill whenever deploying to Laravel Cloud, configuring Cloud environments or resources, using the Cloud CLI, or troubleshooting Cloud deployments.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== phpunit/core rules ===

# PHPUnit

- This project uses PHPUnit. Create tests with `php artisan make:test --phpunit {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/phpunit` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

</laravel-boost-guidelines>

# Reglas de orquestación y arquitectura de sigcm (prioridad sobre las guías genéricas de arriba)

> Esta sección está fuera del bloque `<laravel-boost-guidelines>` a propósito: `boost:update` solo reescribe lo que está dentro de esas etiquetas. No la muevas dentro.
> Si un issue pide cambiar dependencias, crear carpetas base o documentación, el issue lo autoriza y tiene prioridad sobre "no cambies dependencias / no crees docs" de arriba. Fuera de lo que pide el issue, siguen vigentes.

## Quién hace qué
- **Walter Aguilar** es el dueño: decide qué se mergea a `main`.
- **Orquestador** (otro agente): prepara los issues, revisa cada PR, lo levanta en un entorno local con PostgreSQL 17, recorre la UI por rol con capturas y te manda correcciones como comentarios del PR.
- **Tú (agente de implementación)**: implementas **un** issue, con pruebas filtradas, y abres un PR. No haces QA visual ni suites largas.

## Regla de oro: un issue = un PR
1. Un PR cierra exactamente un issue (`Refs #N` en el cuerpo; **no** uses `Closes #N`: el cierre lo decide el orquestador/Walter).
2. Rama: `agent/<modelo>/<issue>-<slug>`, donde `<modelo>` es `grok` o `deepseek`. Ejemplo: `agent/deepseek/52-filament-5-12-4`. Siempre desde la rama base que indique tu prompt (normalmente `orq/integracion`, que el orquestador mantiene al día con lo ya aprobado).
3. No toques archivos que el prompt de la tarea no lista. Si necesitas uno más, dilo en el PR y por qué; no lo cambies "de paso". Dos agentes nunca editan el mismo archivo a la vez: el orquestador ordena las tareas para eso.
4. PR chico: apunta a ≤ 400 líneas de diff sin contar `composer.lock` ni archivos generados. Si no cabe, para y propón dividir.
5. Abre el PR como **draft**, hacia la rama base de tu prompt (normalmente `orq/integracion`; **nunca** hacia `main`). No mergees, no cierres ni reabras issues, no hagas force-push a ramas ajenas, no toques `main`.
6. Máximo **2 rondas** de correcciones por PR. Si la segunda ronda falla, el orquestador divide la tarea.

## Cómo correr pruebas (solo lo relacionado, rápido)
Las pruebas de este repo usan PostgreSQL 17 real (`config(['database.default' => 'pgsql'])` dentro de las pruebas, con transacción). Corre **solo** lo que toca tu cambio:

```bash
php artisan test --compact tests/Feature/NombreDeLaPrueba.php        # un archivo
php artisan test --compact --filter=NombreDelTest                     # un test
vendor/bin/pest --compact tests/Unit/Domain tests/Arch               # dominio puro y arquitectura (milisegundos)
vendor/bin/phpstan analyse --no-progress app/Domain app/Infrastructure   # solo si existe phpstan.neon
vendor/bin/pint --dirty --format agent                                # siempre antes de commitear
```

- La suite actual (43 pruebas, ~6 s) puedes correrla entera mientras siga por debajo de 60 s. Cuando pase de 60 s, corre solo lo filtrado y deja la suite completa y `--parallel` al CI. Di en el PR qué corriste y qué no.
- Límite de tiempo: si un comando pasa de **3 minutos**, cancélalo y repórtalo en el PR; no lo reintentes en bucle.
- No ejecutes `migrate:fresh`, `db:wipe` ni `db:seed` contra una base que no sea tuya. Usa una base de pruebas propia.
- Si tu entorno no tiene PostgreSQL 17, no simules: escribe en el PR "no pude correr X por Y".
- No imprimas ni pegues `.env`, contraseñas, tokens ni salidas de `php artisan env`.

## Convenciones de arquitectura (de `docs/arquitectura` y la guía de arquitectura)
- Código (clases, métodos, columnas) en **inglés**; mensajes y textos de UI en **español** por `lang/es/*.php` (`__('sigcm.…')`). Nada de `->label('texto fijo')` en recursos nuevos.
- Capas: `app/Domain/<Contexto>` (PHP puro, sin Laravel ni Filament), `app/Application` (Actions invocables: verbo en español + entidad, `ReservarCita`, `FirmarConsulta`), `app/Infrastructure` (adaptadores, repositorios, PostgreSQL), `app/Queries` (lecturas para widgets y tablas), `app/Filament` (solo pantallas).
- **Sin `DB::` ni lógica de negocio en `app/Filament`**: los métodos `configure()` de `Schemas/` y `Tables/` solo arman componentes y llaman Actions/Queries. `SigcmDatabaseService` ya fue descompuesto en `Actions`, `Data` y `Queries` (#54).
- Resources con el patrón `Schemas/<X>Form.php`, `Schemas/<X>Infolist.php`, `Tables/<X>Table.php`, `Pages/`, `RelationManagers/`.
- DTO `final readonly` y `declare(strict_types=1)` en código nuevo. Enums con `HasLabel` y `HasColor` (y `HasIcon` si la UI lo usa).
- Todo modelo que aparece en un Resource o RelationManager lleva su Policy (compatible con Shield). Permisos nuevos se registran con Shield, no con `if ($user->hasRole(...))` en las pantallas.
- Fechas: `APP_TIMEZONE=America/La_Paz` y `DB_TIMEZONE=America/La_Paz` usando `TIMESTAMPTZ` en PostgreSQL 17; se muestran en `America/La_Paz` (`d/m/Y H:i`). Nada de `now()` sin pensar en zona.
- Base de datos: no quites ni debilites FK `RESTRICT`, el `EXCLUDE gist` de citas, los triggers de auditoría ni la inmutabilidad de consultas firmadas. Cambios de esquema solo con migración nueva y reversible; nunca edites una migración ya aplicada.
- Plugins reutilizables `booking-slots/*` (privados): `booking-slots/core` (`BookingSlots\Core`, PHP puro), `booking-slots/filament` (`BookingSlots\Filament`, plugin de agenda) y `booking-slots/filament-kit` (`BookingSlots\FilamentKit`, kit de UI). Se consumen por Composer con `@dev` y repositorio `path`. **No metas lógica específica de sigcm dentro de esos paquetes**: se inyecta con contratos (`ScheduleProvider`, `OccupancyProvider`, `HolidayProvider`, `ConflictDetector`) y closures del plugin.
- Preferir lo nativo de Filament v5 antes que un paquete de terceros. No agregues paquetes de Composer/npm que el issue no mencione.

## Lista de "no hacer"
- No tocar `main` ni mergear. No cerrar ni reabrir issues.
- No commitear `.env`, claves, tokens, volcados de base de datos reales ni capturas con datos personales o contraseñas.
- No imprimir secretos en logs, comentarios del PR o la descripción.
- No cambiar versiones de Laravel/Filament/Livewire/PHP ni agregar paquetes fuera de lo que pide el issue.
- No desactivar ni saltar pruebas, reglas de Pint/Larastan ni `strict_types` para que "pase".
- No usar `--no-verify`, `git push --force` sobre ramas que no sean tuyas, ni reescribir historia publicada.
- No tocar puertos ni procesos de otros servicios en el equipo; no levantar servidores en 8069, 8072, 8085, 8090, 5432, 8110, 5183.
- No eliminar datos clínicos: la historia clínica se conserva (archivar/anular, nunca borrar).
- No mezclar refactor y cambio de comportamiento en el mismo PR.

## Definición de hecho (todo debe cumplirse)
- [ ] Los criterios de aceptación del issue se cumplen uno por uno (cítalos en el PR con ✅/❌).
- [ ] Pruebas nuevas o ajustadas para lo que cambió, en español, y pasan: lista el comando exacto que corriste.
- [ ] `vendor/bin/pint --dirty --format agent` sin cambios pendientes.
- [ ] Sin `DB::` nuevo en `app/Filament`, sin textos fijos en español dentro del PHP de la UI.
- [ ] Sin archivos fuera de los listados en la tarea (o justificados en el PR).
- [ ] Sin secretos ni datos personales en el diff.
- [ ] La descripción del PR usa la plantilla (`.github/pull_request_template.md`) y dice **cómo verificar a mano** en la UI: ruta, rol y datos de prueba.

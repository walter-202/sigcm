# Backlog de Clean Architecture, Paquetes y Portabilidad Políglota (SIGCM)

> Documento consolidado tras completar las **Olas 1–5** de consolidación arquitectónica en `main` (`4172419..dec4854`). Complementa el backlog funcional en [backlog-sigcm.md](../producto/backlog-sigcm.md) y la épica [#60](https://github.com/walter-202/sigcm/issues/60).

---

## 1. Línea base arquitectónica verificada (`dec4854`)

| Métrica | Valor verificado |
| --- | --- |
| Rango en `main` | `4172419..dec4854` (5 olas) |
| Archivos intervenidos (únicos) | **71** (`22` creados, `48` modificados, `1` eliminado) |
| Diff acumulado | **`+1,997` / `-1,920`** líneas |
| Tamaño actual de `app/` | **277 archivos PHP / 21,628 LOC** (`app/Services/` eliminado) |
| Deuda restante en `phpstan-baseline.neon` | **91 entradas / 457 líneas** (`-108` líneas depuradas) |
| Calidad automatizada | Pint sin pendientes · PHPStan `0` errores · Pest Arch `17 passed (76 assertions)` |

### Resumen por ola

| Ola | Commit | Archivos | `+` | `-` | Entregable principal |
| --- | --- | ---: | ---: | ---: | --- |
| **Ola 1** | `5fa075b` | 20 | `+430` | `-346` | Eliminado `DB::` de `app/Filament/**`, enum `FollowUpStatus`, primera poda de `SigcmDatabaseService`, refuerzo de `tests/Arch`. |
| **Ola 2** | `20fcd63` | 21 | `+392` | `-588` | Extraídas `EmitirReceta`, `SustituirReceta`, `RevisarInformeDiagnostico` y `AuditoriaContextualQuery`; compactado `AuditSummary` (`426 → 243` LOC). |
| **Ola 3** | `c14b98a` | 18 | `+418` | `-308` | Inversión de dependencias en `packages/cobros/filament` (`TenantResolver` + `SigcmTenantResolver`); extraídas `AgendaEventosQuery` y `CobroPagosQuery`; compactados `AgendaCalendarWidget` (`622 → 510`) y `ViewCharge` (`475 → 345`). |
| **Ola 4** | `4714207` | 12 | `+521` | `-400` | Extraídas `FirmarConsulta`, `RegistrarYFirmarConsulta`, `ResumenClinicoDashboardQuery` y `LaboratorioDclQuery`; `App\Filament` sin dependencias hacia `SigcmDatabaseService`. |
| **Ola 5** | `dec4854` | 18 | `+287` | `-329` | Migrados los últimos 7 tests y **eliminado `SigcmDatabaseService`** (`712 → 0`); extraídas `PacienteResumenQuery` y `ConsultaFirmaOpcionesQuery`; compactados `PatientInfolist`, `MedicalConsultationForm` y `MedicalConsultationResource`. |

---

## 2. Alineación con épicas e issues existentes (`#52–#61`)

| Issue | Estado en `main` | Relación con este backlog |
| --- | --- | --- |
| **#54** (`ARQ-03`) | **Implementado en `main`** (pendiente de cierre por el dueño) | Comentado con evidencia de los 5 commits (`#54#issuecomment-7591352207`). |
| **#52** | Abierto | Actualizaciones pasadas de Filament `5.12.4`; este backlog abre `#105` para el siguiente lote menor/parche (`13.46`, `5.12.5`, `8.6`, Vite `8.4`). |
| **#53** | Abierto | Base Pint + PHPStan + Arch operativa; `#106` lleva `phpstan-baseline.neon` a cero. |
| **#55 – #61** | Abiertos | Paquetes reutilizables (`booking-slots/*`, `cobros/*`), clusters/Policies (`#57`), salida de plugins externos (`#56`, `#58`) y documentación (`#59`). |

---

## 3. Backlog priorizado (`ARQ-09` a `ARQ-14`)

### P1 — Mantenimiento, tipado estricto y limpieza UI restante

| ID | Issue | Talla | Foco | Criterios clave de aceptación |
| --- | --- | :---: | --- | --- |
| **ARQ-09** | [#105](https://github.com/walter-202/sigcm/issues/105) | S | Actualización de dependencias menores/parches | Subir Laravel `13.43→13.46`, Filament `5.12.4→5.12.5`, Spatie Permission `8.5→8.6.1`, Larastan `3.15→3.16`, PHPUnit `12.5.33→12.5.48`, Tinker `3.2`, Boost `2.11.1`, PAO `1.1.6`, League CSV `9.31.1`, Vite `8.4.2`, Concurrently `10.1.0` e instalar `@laravel/multiplex` `0.4.5`; `composer audit`, `npm run build` y suite en verde. |
| **ARQ-10** | [#106](https://github.com/walter-202/sigcm/issues/106) | M | Cero deuda estática en PHPStan | Añadir `@property` y generics `@return BelongsTo/HasMany<..., $this>` en `app/Models/*.php`; eliminar `phpstan-baseline.neon` (`91` entradas → `0`) manteniendo `0` errores sin supresiones inline. |
| **ARQ-11** | [#107](https://github.com/walter-202/sigcm/issues/107) | M | Compactar foco restante en UI | Extraer lecturas/validaciones de `AppointmentResource` (`282` LOC), `AppointmentForm` (`259`), `UserAssignmentGuard` (`252`), `PrescriptionsRelationManager` (`246`) y `ClinicalOrdersRelationManager` (`231`) hacia `app/Queries/` y vistas Blade, reduciendo >= 20% de LOC/ramas. |

### P2 — Portabilidad políglota (Laravel → Go / Rust / .NET)

| ID | Issue | Talla | Foco | Criterios clave de aceptación |
| --- | --- | :---: | --- | --- |
| **ARQ-12** | [#108](https://github.com/walter-202/sigcm/issues/108) | L | Dominio puro + Puertos/Adaptadores | Extraer entidades, Value Objects e invariantes puros a `app/Domain/<Contexto>/` sin Eloquent/Laravel, con contratos en la frontera, adaptadores PostgreSQL en `app/Infrastructure/` y Composition Root en `app/Providers/`. |
| **ARQ-13** | [#109](https://github.com/walter-202/sigcm/issues/109) | M | Transactional Outbox en PostgreSQL 17 | Tabla `outbox_messages` escrita dentro de la misma transacción que `FirmarConsulta`, `ReprogramarCita` y eventos de `Cobros`, con relay idempotente y pruebas de rollback/reintento. |
| **ARQ-14** | [#110](https://github.com/walter-202/sigcm/issues/110) | M | Contratos OpenAPI 3.1 + Strangler Fig | Especificación OpenAPI 3.1 en `docs/arquitectura/contratos/` para Agenda y Cobros + suite *black-box* (HTTP + estado en PostgreSQL 17) reusable si un contexto se reescribe en Go/Rust/.NET. |

---

## 4. Guía de portabilidad Clean Architecture / Hexagonal

Si en el futuro un contexto acotado (por ejemplo **Agenda** o **Cobros**) migra de Laravel hacia **Go**, **Rust** o **.NET**, el mapeo estructural equivalente es el siguiente:

| Capa / Concepto | SIGCM hoy (Laravel 13 + PHP 8.3) | Go (*Wild Workouts / Three Dots*) | Rust (*Zero to Production*) | .NET (*Ardalis / Jason Taylor*) |
| --- | --- | --- | --- | --- |
| **Regla de Dependencia** | Validada en `tests/Arch/ArchitectureTest.php` | Paquetes `domain` sin imports de infra/HTTP | Módulos `domain` con campos privados + `Newtypes` | Proyectos `Domain` → `Application` sin EF/ASP.NET |
| **Dominio e Invariantes** | `app/Domain/*` + `app/Enums/*` | `internal/<ctx>/domain/` (structs puros) | `src/domain/` (`try_new`/`parse` infalibles) | `Domain/` (Entities, Value Objects, Domain Events) |
| **Puertos (Contratos)** | Interfaces en núcleo (`TenantResolver`, `SlotFinder`) | Interfaces pequeñas en el consumidor (`app/`) | `trait` (`#[async_trait]` / `Send + Sync`) | Interfaces en `Application/Common/Interfaces` |
| **Casos de uso (CQRS)** | `app/Actions/*` (escritura) + `app/Queries/*` (lectura) | `app/command/` + `app/query/` | Casos de uso / servicios de aplicación sobre `trait` | Comandos y Queries por caso de uso (MediatR/Vertical Slices) |
| **Adaptadores de entrada** | `app/Filament/*`, Controllers HTTP | `adapters/http/` (`chi`/`gin`), gRPC | Extractores y handlers (`axum`/`actix-web`) | Minimal APIs / FastEndpoints / REPR |
| **Adaptadores de salida** | `app/Models/*`, `app/Infrastructure/*` | `adapters/postgres/` (`pgx`) | `adapters/postgres/` (`sqlx`) | `Infrastructure/Persistence/` (EF Core / Dapper) |
| **Composition Root** | `app/Providers/*` (`CobrosAppServiceProvider`) | `cmd/api/main.go` | `src/startup.rs` (`AppState` con `Arc`) | `Program.cs` + `DependencyInjection.cs` |
| **Integridad e historial** | **PostgreSQL 17** (`EXCLUDE gist`, `RESTRICT`, triggers JSONB, SPs, DCL) | Mismo esquema y SPs/triggers vía `pgx` | Mismo esquema y SPs/triggers vía `sqlx` | Mismo esquema y SPs/triggers vía `Npgsql` |
| **Eventos entre servicios** | `outbox_messages` en la misma transacción (`ARQ-13`) | Relay hacia NATS/Kafka/HTTP | Worker Tokio leyendo `outbox_messages` | BackgroundService / MassTransit Outbox |

### Principios operativos antes de migrar un módulo
1. **No hacer *big-bang*:** aplicar *Strangler Fig* detrás de un reverse proxy moviendo un solo contexto acotado por vez.
2. **PostgreSQL 17 como contrato estable:** conservar en BD los invariantes críticos (`EXCLUDE gist` de agenda, inmutabilidad de consultas firmadas, auditoría) para que PHP, Go, Rust o .NET compartan exactamente las mismas garantías.
3. **Pruebas *black-box* primero:** antes de reescribir un servicio en otro lenguaje, fijar sus contratos OpenAPI y una suite que solo inspeccione respuesta HTTP + estado resultante en PostgreSQL (`ARQ-14`).

### Referencias de arquitectura consultadas
- Robert C. Martin (*The Clean Architecture*, `cleancoder.com`) — Regla de Dependencia y anillos concéntricos.
- Alistair Cockburn (*Hexagonal Architecture / Ports and Adapters*, `cockburn.us`).
- Mark Seemann (*Dependency Injection / Composition Root*).
- Martin Fowler (*Strangler Fig Application*, `martinfowler.com`).
- Three Dots Labs (*Wild Workouts Go DDD* — `github.com/ThreeDotsLabs/wild-workouts-go-ddd-example`).
- ThoughtWorks (*Hexagonal & Evolutionary Architectures*).
- Luca Palmieri (*Zero to Production in Rust* — `zero2prod.com`).
- Microsoft Learn (*Common Web Application Architectures*).
- Steve "Ardalis" Smith (`ardalis/CleanArchitecture`) y Jason Taylor (`JasonTaylorDev/CleanArchitecture`).
- Spatie (*Laravel Beyond CRUD* — `spatie.be`).
- Chris Richardson (*Microservices Patterns / Transactional Outbox*, `microservices.io`) y Jimmy Bogard (*Vertical Slice Architecture*).

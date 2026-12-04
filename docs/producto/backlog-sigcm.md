# Backlog de SIGCM

**Sin fechas.** El avance se mide por **capacidad entregada y verificada**, no por calendario. Cada tarea indica talla, dependencias y criterio de aceptación; se toma la primera tarea desbloqueada del orden establecido.

- **Contexto y decisiones:** [roadmap-sigcm.md](./roadmap-sigcm.md).
- **Alcance v1:** [README principal](../../README.md).
- **Reglas de código:** [`.ai/rules/`](../../.ai/rules/index.md).

**Tallas:** `S` = una sesión de trabajo; `M` = dos o tres; `L` = requiere diseño previo y varias sesiones. La talla no es un plazo: sirve para elegir el siguiente paso y dividir tareas grandes.

---

## 0. Estado de ejecución

| ID | Estado | Evidencia |
|---|---|---|
| BASE-01 | **Hecho** | `docs/producto/roadmap-sigcm.md`, este backlog y enlaces desde `README.md` |
| BASE-03 | **Hecho** | `phpunit.xml` apunta a `sigcm_test`; `sigcm_test` se crea desde `sql/` y el comando quedó documentado en el README |
| BASE-04 | **Hecho** | **54/54 pruebas verdes, 559 aserciones**, sobre `sigcm_test` |
| BASE-02 | **Descartado** | Se eliminó el workflow: GitHub Actions resulta escaso para el proyecto. La verificación es local y obligatoria (suite + Pint) antes de integrar |
| SEC-01 | **Hecho** | `config/app.php` en `America/La_Paz`; zona horaria de sesión de PostgreSQL en `America/La_Paz`; prueba `SigcmTimezoneTest` |
| SEC-06 | **Hecho** | `->strictAuthorization()` + 10 policies nuevas (`PatientAllergy`, `PatientCondition`, `PatientMedication`, `ClinicalDocument`, `CareEpisode`, `FollowUpPlan`, `ConsultationAmendment`, `ClinicalOrder`, `Referral`, `AppointmentReschedule`); `SigcmAuthorizationTest` |
| SEC-07 | **Hecho** | Alergias en solo lectura para recepción, filtradas a `clinical_status = 'active'`; el personal clínico escribe con el permiso `Update:PatientAllergy` |
| AGENDA-03 | **Hecho** | Estado fuera del formulario; cancelación, inasistencia y reprogramación por acciones con permiso, motivo y bitácora; `SigcmAppointmentStatusTest` |
| SEC-03 | **Cerrado — falso positivo** | No hay despliegue productivo ni credenciales reales todavía: no existe secreto que proteger. Se reabre cuando haya un entorno con datos reales |

**Hallazgo de SEC-01:** al pasar la aplicación a `America/La_Paz`, Eloquent seguía enviando fechas sin offset y PostgreSQL las interpretaba en la zona de la sesión (`UTC`). Resultado: una cita de las 09:00 se guardaba como 09:00 UTC, es decir 05:00 en Bolivia, con un desplazamiento de cuatro horas. Se corrigió fijando `timezone` en la conexión `pgsql` (y `pgsql_asistente`), de modo que la hora local se interpreta y se lee igual. La prueba verifica el instante real en UTC y la hora local mostrada.

**Base de pruebas:** la suite corría contra `db_sigcm` por un caso especial en `config/database.php`. Eso hacía que una prueba fallara por deriva de datos del entorno de desarrollo (`SIG-17`, plan de seguimiento ya no pendiente) y que las pruebas pudieran escribir en datos de trabajo. Ahora corre contra `sigcm_test`, creada desde `sql/` y sembrada con el seeder.

---

## 1. Estado de partida (verificado en el repo)

| Área | Qué existe hoy | Evidencia |
|---|---|---|
| Dominio | 27 tablas, `EXCLUDE` por médico, inmutabilidad de consultas firmadas, recetas encadenadas, auditoría `JSONB` | `sql/01_*.sql`, `sql/02_*.sql` |
| Modelos | 25 modelos Eloquent | `app/Models/` |
| Panel | 7 recursos (pacientes, médicos, citas, historias, consultas, auditoría, usuarios), 2 páginas, 4 widgets | `app/Filament/` |
| Autorización | 9 policies + Shield + 3 roles (`super_admin`, `medico`, `recepcion`) | `app/Policies/`, `DatabaseSeeder` |
| Lógica de BD | `SigcmDatabaseService`: firma, reprogramación, valorización, vistas y DCL | `app/Services/SigcmDatabaseService.php` |
| Pruebas | **54 métodos** en 15 clases, contra PostgreSQL (`sigcm_test`) | `tests/Feature/`, `tests/Unit/` |
| Integración continua | **No se usa**: verificación local obligatoria antes de integrar | — |
| Multi-sede | **No existe** (`sites` / `site_id`) | `sql/01_*.sql` |
| Caja / SIAT / pagos | **No existe** | — |
| Zona horaria | `America/La_Paz` en la app y en la sesión de PostgreSQL | `config/app.php`, `config/database.php`, `tests/Feature/SigcmTimezoneTest.php` |

> La línea base está verificada: **45/45 pruebas verdes (519 aserciones)** sobre `sigcm_test`, con PHP 8.3 y PostgreSQL 17. Ejecutar siempre así; no contra `db_sigcm`.

---

## 2. Reglas de operación del backlog

1. **Una tarea a la vez por persona.** Terminar, verificar y recién entonces tomar la siguiente.
2. **Respetar dependencias.** Una tarea con dependencia abierta no se empieza; se elige otra desbloqueada.
3. **Nada se marca hecho sin su criterio de aceptación cumplido** y sin `php artisan test` + `vendor/bin/pint --test` verdes.
4. **Sin fechas ni estimaciones de calendario.** Si una tarea no cabe en una sesión, se divide; no se estira.
5. **Cambios de alcance o de dependencias** (`composer`, versiones, hosting) se aprueban antes de ejecutarse.
6. **`main` no recibe fusiones directas** de trabajo en curso: rama por tarea y PR en borrador.

---

## 3. Etapa 0 — Línea base y seguridad para pacientes reales

**Criterio de salida de la etapa:** respaldo y restauración probados; sesión, MFA y contraseñas endurecidas; hora de Bolivia correcta; auditoría con autor; suite y Pint verdes en local.

### EP-BASE · Disciplina de entrega

| ID | Tarea | Talla | Depende de | Criterio de aceptación |
|---|---|---|---|---|
| BASE-01 | Documentación de producto consolidada (este backlog + roadmap) y enlaces desde el README | S | — | `docs/producto/` enlazado desde `README.md`; sin afirmaciones desactualizadas sobre recursos y pruebas |
| BASE-02 | ~~Integración continua en GitHub Actions~~ — **descartado** por costo | S | — | No se usa CI. La puerta de calidad es local: `php artisan test` y `vendor/bin/pint --test` antes de integrar |
| BASE-03 | Suite local reproducible sobre `sigcm_test` | M | — | Comando documentado que crea `sigcm_test` desde `sql/` y ejecuta las 43 pruebas con `DB_CONNECTION=pgsql`; sin depender de `db_sigcm` de desarrollo |
| BASE-04 | Primera corrida verde registrada | S | BASE-03 | 45/45 pruebas verdes en local; resultado anotado (§0) |

### EP-SEC · Seguridad y cumplimiento mínimo (#2, #3, #4, #5, #10, #18, #42, #46, #47)

| ID | Tarea | Talla | Depende de | Criterio de aceptación |
|---|---|---|---|---|
| SEC-01 | Zona horaria `America/La_Paz` y formatos `d/m/Y` | S | — | **Hecho:** app y sesión de PostgreSQL en `America/La_Paz`; prueba de que una cita de las 09:00 se guarda en el instante correcto y se muestra a las 09:00; fechas de tablas y formularios en `d/m/Y` |
| SEC-02 | Endurecimiento de sesión, cabeceras y TLS a la BD (#47) | M | — | Expiración de sesión, `Secure`/`HttpOnly`/`SameSite`, HSTS y cabeceras de seguridad; conexión a PostgreSQL con TLS en producción; usuario de BD **sin** privilegios de dueño |
| SEC-03 | Credenciales demo fuera de producción (#2) | S | — | El seeder exige contraseñas por entorno o no crea usuarios con clave fija cuando `APP_ENV=production`; prueba que falla si se intenta sembrar demo en producción |
| SEC-04 | MFA configurable por rol (#18, D6) | M | SEC-02 | `multiFactorAuthentication([...])` activo; ajuste `mfa_required_roles` (vacío por defecto); prueba con rol obligado y rol exento |
| SEC-05 | Pefil con contraseña actual y política de contraseñas (#10, D7) | S | — | `->profile()` exige contraseña actual; ajuste `require_password_on_sign` por defecto `true`; prueba de cambio de contraseña |
| SEC-06 | `strictAuthorization()` y cierre de permisos por recurso (#4) | M | — | **Hecho:** panel con `strictAuthorization()`; policy para cada modelo expuesto; matriz rol × recurso probada con los tres roles |
| SEC-07 | Recepción con acceso mínimo: alergias en solo lectura (#19, D4) | S | SEC-06 | **Hecho:** recepción ve solo alergias activas y no puede crear, editar ni borrar; la escritura se deniega por policy |
| SEC-08 | Autoría de firma: `signed_by_user_id` + `sign_on_behalf` (#5, D5) | M | — | Consulta firmada registra autor real; `super_admin` puede firmar por un médico solo con el permiso y queda auditado quién firmó y por quién |
| SEC-09 | Registro de lecturas de la HCE y acceso de emergencia con motivo (#8, #44) | M | SEC-08 | Cada apertura de historia o consulta genera evento de lectura con actor, paciente y motivo; el acceso de emergencia exige motivo y queda marcado |
| SEC-10 | Consentimiento informado, rechazo e información firmada (#43) | M | BASE-03 | Registro de consentimiento con versión, fecha y evidencia; rechazo de tratamiento registrado; prueba de consulta sin consentimiento según la regla que se defina |
| SEC-11 | Retención, archivo y borrado lógico (#46) | M | — | Nada clínico se borra físicamente; estados de archivo pasivo/especial; prueba de que un `DELETE` clínico no elimina la fila |
| SEC-12 | Respaldo, documentos persistentes y restauración probada (#42) | L | SEC-02 | Backup automático de BD y de documentos fuera del disco efímero; **restauración ejecutada y verificada** en un entorno limpio; procedimiento escrito; sin esto no se atienden pacientes reales |

> **Compuerta:** SEC-12 bloquea el uso con pacientes reales. Ninguna otra tarea de la etapa 1 se considera «lista para producción» antes de SEC-12.

---

## 4. Etapa 1 — Paridad operativa con clinic

**Criterio de salida:** recepción, médico y caja operan el día completo en SIGCM; multi-sede activa; consentimiento y retención en uso.

### EP-MULTI · Multi-sede (D1, #36–#40)

| ID | Tarea | Talla | Depende de | Criterio de aceptación |
|---|---|---|---|---|
| MULTI-01 | Modelo `sites` y `site_id NOT NULL` en tablas operativas | L | SEC-12 | Migración nueva (no editar la base instalada) con `sites` y `site_id` en agenda, caja y facturas; paciente y expediente **sin** `site_id` porque son de la empresa; FK `RESTRICT` y trigger de auditoría |
| MULTI-02 | Tenancy de Filament con la sede como tenant | M | MULTI-01 | `->tenant(Site::class)`, `HasTenants`, `canAccessTenant`, `tenantMiddleware`; un usuario sin sede asignada no entra; prueba de acceso permitido/denegado |
| MULTI-03 | RLS en PostgreSQL y policies por sede | L | MULTI-01 | Políticas RLS por `site_id`; la sesión web no puede leer otra sede ni con una consulta manual; prueba intentando leer datos de otra sede |
| MULTI-04 | Filtrado manual en widgets, selects y exportaciones | M | MULTI-02 | Widgets, `Select` de relación y exportaciones Excel filtran por sede; prueba con dos sedes y un usuario de cada una |
| MULTI-05 | Prueba de aislamiento por sede | S | MULTI-03 | Test dedicado: dos sedes, dos usuarios, cero filas cruzadas en listados, exportaciones y reportes |

### EP-AGENDA · Agenda y ciclo de la cita (#6, #17, #22, #114)

| ID | Tarea | Talla | Depende de | Criterio de aceptación |
|---|---|---|---|---|
| AGENDA-01 | Plantillas de horario por médico/sede/servicio con `slot_minutes` (D2) | L | MULTI-01, SEC-01 | Tabla de plantillas con día, hora inicial/final y `slot_minutes` (30 o 45); generación de slots; prueba de plantilla de 30 y de 45 min |
| AGENDA-02 | Slots, detección de huecos y rechazo de fechas pasadas | M | AGENDA-01 | No se puede reservar en el pasado ni sobre un slot ocupado; la UI muestra huecos libres; prueba de ambas prohibiciones |
| AGENDA-03 | Estados de cita solo por acciones (#6, #22) | M | — | **Hecho:** el `Select` de estado salió del formulario; transiciones por acciones con permiso y motivo; prueba de que el estado no se puede fijar editando el formulario |
| AGENDA-04 | Estado «vencida» corregible con motivo (D3, #114) | M | AGENDA-03 | Job con tolerancia configurable marca vencidas; corrección exige motivo y deja bitácora; CHECK de estados actualizado en migración nueva |
| AGENDA-05 | Reprogramación con motivo y bitácora | S | AGENDA-03 | Reprogramar exige motivo, registra horario anterior y nuevo, y audita autor; `appointment_reschedules` ya existe |
| AGENDA-06 | Pantalla «Hoy» por sede y check-in en un clic (#19, #20, #21) | M | MULTI-02, AGENDA-03 | Recepción ve solo la agenda de su sede, con llegada en un clic y búsqueda por CI/nombre/celular |

### EP-ADM · Admisión e identidad (D8, #19)

| ID | Tarea | Talla | Depende de | Criterio de aceptación |
|---|---|---|---|---|
| ADM-01 | CI o pasaporte, nombre y celular obligatorios; resto opcional | M | — | Formulario y BD coherentes: documento (CI/pasaporte) obligatorio, nombre y celular obligatorios; sexo y nacimiento opcionales; validación en migración nueva si la columna pasa a `NOT NULL` |
| ADM-02 | Limpieza de datos semilla para producción | S | ADM-01 | Los 270 registros demo no se cargan cuando `APP_ENV=production`; prueba que falla si se intenta |
| ADM-03 | Búsqueda por CI/nombre/celular con `pg_trgm` | S | ADM-01 | Índices `pg_trgm`; búsqueda tolerante a tildes y errores de tipeo; prueba de tiempo de respuesta con el volumen semilla |
| ADM-04 | Alta rápida con cobro en el mismo flujo | M | MULTI-02, FIN-01 | Recepción da de alta, agenda y cobra sin salir del flujo; prueba de punta a punta con transacción revertida |

### EP-HCE · Consulta e historia clínica (#23, #24, #25)

| ID | Tarea | Talla | Depende de | Criterio de aceptación |
|---|---|---|---|---|
| HCE-01 | Consulta guiada por pasos con antecedentes y alergias visibles (#23) | M | — | `Wizard`/`Tabs` con antecedentes, alergias activas, diagnóstico y plan; no se puede firmar sin secciones mínimas; prueba de firma bloqueada |
| HCE-02 | Signos vitales con rangos y alertas (#24) | M | HCE-01 | Rangos de referencia por edad; valores fuera de rango se destacan; prueba de rango normal y anormal |
| HCE-03 | Órdenes con catálogo y rangos de referencia (parte de #25/#49) | M | HCE-01 | Catálogo de estudios; orden con rango de referencia; revisión trazable |
| HCE-04 | Plantillas de receta y PDF verificable (parte de #48) | M | — | Plantilla por médico; PDF con hash y código de verificación; la sustitución encadenada sigue intacta (prueba existente verde) |
| HCE-05 | Integridad documental: hash y código de verificación (#48) | M | SEC-08 | Todo documento emitido guarda hash y código verificable; prueba de alteración detectada |

### EP-FIN · Caja, cobros y SIAT (#39, #40, #51)

| ID | Tarea | Talla | Depende de | Criterio de aceptación |
|---|---|---|---|---|
| FIN-01 | Apertura y cierre de caja con arqueo (#39) | L | MULTI-03 | Apertura con monto inicial, movimientos y cierre con diferencia calculada; una caja abierta por sede y turno; prueba de doble apertura rechazada |
| FIN-02 | Movimientos y cobros pendientes (#40) | M | FIN-01 | Cobros en efectivo/QR con estado; pendientes listados por sede; montos en centavos; prueba de redondeo y de cobro duplicado |
| FIN-03 | QR Baneco con estado en vivo y webhook | L | FIN-02 | QR por cobro, webhook idempotente, estado en pantalla; prueba de webhook repetido sin duplicar el cobro |
| FIN-04 | Reimpresión y comprobantes | S | FIN-02 | Reimpresión desde caja con marca de reimpresión y auditoría |
| FIN-05 | Facturación SIAT sector 17 por sede (#51) | L | FIN-02, MULTI-03 | Factura con datos fiscales por sede, en cola; prueba de reintento y de error de SIAT sin perder el cobro |

---

## 5. Etapa 2 — Superación de clinic

**Criterio de salida:** médico y recepción prefieren SIGCM; caja con QR; derechos del paciente implementados.

| ID | Tarea | Talla | Depende de | Criterio de aceptación |
|---|---|---|---|---|
| OPS-01 | Escritorio por sede y fecha con `HasFiltersForm` (#27) | M | MULTI-02 | Widgets filtrables por sede y rango de fechas, con filtros persistentes |
| OPS-02 | Reportes de producción, ausentismo y ocupación | M | OPS-01 | Reporte por sede con exportación; cifras cuadran con las citas del período |
| OPS-03 | Notificaciones internas en base de datos (D9, #29) | S | — | `databaseNotifications()` con avisos de cita y resultados; correo/WhatsApp quedan fuera de esta etapa |
| OPS-04 | `->spa()` y búsqueda global con atributos propios (#21, #26) | S | — | Navegación SPA; Spotlight busca por CI, nombre y celular |
| OPS-05 | Rendimiento: eager loading, índices y 25 filas (#26) | M | — | Sin N+1 en listados; índices por filtro; colas para PDF y notificaciones; medición antes/después documentada |
| DER-01 | Derechos del paciente: copia, rectificación y divulgaciones (#45) | M | SEC-09 | Solicitud registrada, entrega con trazabilidad, rectificación por enmienda y registro de divulgaciones |
| DER-02 | Acceso de emergencia auditado extremo a extremo (#44) | S | SEC-09 | Acceso de emergencia visible en bitácora con motivo, actor y paciente |

---

## 6. Etapa 3 — Madurez e interoperabilidad

**Criterio de salida:** datos codificados con estándares, export FHIR, portal del paciente y registro de tratamientos.

| ID | Tarea | Talla | Depende de | Criterio de aceptación |
|---|---|---|---|---|
| INT-01 | Catálogos CIE-10 y LOINC (#49) | L | HCE-03 | Diagnósticos con CIE-10 y órdenes con LOINC; búsqueda por código y descripción; prueba de código inválido rechazado |
| INT-02 | Export HL7 FHIR R4 (#49) | L | INT-01 | Export de Patient, Encounter y Observation validado contra el esquema FHIR R4 |
| INT-03 | Registro de tratamientos, riesgos e incidentes (#50) | M | SEC-02 | Registro de actividades de tratamiento, matriz de riesgos e incidentes con responsable y estado |
| INT-04 | Portal del paciente (ADM-10) | L | DER-01, INT-02 | Acceso autenticado a citas, resultados liberados y documentos verificables; aislamiento por paciente probado |
| INT-05 | Notificaciones externas: correo y WhatsApp (D9) | M | OPS-03 | Canal configurable por tipo de aviso; reintentos en cola; sin datos clínicos en el mensaje |

---

## 7. Orden recomendado (por eficiencia, no por fecha)

El criterio es **desbloquear lo que más trabajo posterior evita** y **reducir riesgo legal antes de tocar datos reales**:

1. **BASE-01** — documentación consolidada (hecho con este par de documentos).
2. **BASE-03 → BASE-04** — sin suite reproducible, cada tarea posterior se valida a mano y se degrada. Sin CI: verificación local.
3. **SEC-01 → SEC-03 → SEC-06 → SEC-07** — baratas, alto impacto y sin dependencias: hora correcta, sin credenciales demo, autorización estricta, recepción con acceso mínimo.
4. **SEC-12** — respaldo y restauración. Es la compuerta a pacientes reales; cuanto antes se cierre, antes se puede operar.
5. **SEC-08 → SEC-09 → SEC-10 → SEC-11** — autoría, lecturas, consentimiento y retención: cadena legal del expediente.
6. **SEC-02, SEC-04, SEC-05** — endurecimiento y MFA; dependen de decisiones de despliegue.
7. **MULTI-01 → MULTI-03 → MULTI-02 → MULTI-04 → MULTI-05** — la multi-sede se hace **antes** de caja; hacerlo después obliga a rehacer recursos, policies, vistas SQL y DCL.
8. **AGENDA-03 → AGENDA-01 → AGENDA-02 → AGENDA-04 → AGENDA-05 → AGENDA-06** — estados primero (evita retrabajo en toda la agenda), luego plantillas y slots.
9. **ADM-01 → ADM-02 → ADM-03**, después **FIN-01 → FIN-02 → FIN-04 → FIN-03 → FIN-05**.
10. **HCE-01 → HCE-02 → HCE-03 → HCE-04 → HCE-05**, y en paralelo **OPS-01/OPS-05** cuando la agenda ya tenga datos reales.
11. Etapa 3 al final, cuando exista volumen y los catálogos estén acordados.

**Por qué este orden:**

- Lo estructural (multi-sede, estados, autoría) va antes que lo funcional (caja, reportes) porque cambiarlo después multiplica el retrabajo.
- Lo legal (respaldo, consentimiento, retención, lecturas) va antes que lo comercial (QR, SIAT), porque habilita atender pacientes.
- Lo barato y desbloqueante (zona horaria, suite local, permisos) va primero aunque no se vea en pantalla.

---

## 8. Próximas cinco tareas

Las cinco tareas anteriores están cerradas (§0). El siguiente bloque es:

| Orden | ID | Por qué ahora |
|---|---|---|
| 1 | **SEC-12** | Respaldo y restauración probados: compuerta para atender pacientes reales. |
| 2 | **MULTI-01** | Modelo de sedes antes de construir caja, facturación y reportes por sede. |
| 3 | **AGENDA-01** | Plantillas de horario y `slot_minutes`; habilita slots, huecos y vencimiento. |
| 4 | **AGENDA-04** | Estado «vencida» corregible, con el CHECK de estados en migración nueva. |
| 5 | **ADM-01** | Identidad obligatoria (CI/pasaporte, nombre, celular) y limpieza de semillas. |

SEC-12 y MULTI-01 no compiten: si hay cualquier uso real, SEC-12 va primero. MULTI-01 conviene antes de FIN-01 porque la caja cuelga de la sede.

---

## 9. Decisiones pendientes que bloquean tareas

| Decisión | Bloquea | Valor por defecto si no se decide |
|---|---|---|
| ¿Multi-sede en el modelo ahora o después? | MULTI-01 a MULTI-05, FIN-05, OPS-01 | **Ahora**: D1 ya la aprobó y el costo crece con cada recurso nuevo |
| ¿CI/pasaporte obligatorio en BD o solo en formulario? | ADM-01 | Obligatorio en ambos; implica limpiar los 270 seeds |
| ¿Hosting real con backups? (Render gratuito expira a los 30 días) | SEC-12, SEC-02 | Proveedor con disco persistente y backups automáticos |
| ¿«Vencida» se calcula o se persiste? | AGENDA-04 | Persistida por job, corregible con motivo (D3) |
| ¿Se adopta Pest 4? | BASE-02 | **No**: se mantiene PHPUnit 12 |
| ¿`spatie/laravel-settings` para D2–D9? | SEC-04, SEC-05, AGENDA-01 | Sí, cuando la primera tarea que lo necesite lo requiera; hoy los ajustes pueden ir en `config/` |

---

## 10. Trazabilidad informe → backlog

| Bloque del informe | Dónde vive en el backlog |
|---|---|
| D1 multi-sede | `MULTI-01`–`MULTI-05` |
| D2 slots | `AGENDA-01`, `AGENDA-02` |
| D3 vencida | `AGENDA-04` |
| D4 recepción y alergias | `SEC-07` |
| D5 firma por otro | `SEC-08` |
| D6 MFA | `SEC-04` |
| D7 contraseña al firmar | `SEC-05` |
| D8 identidad obligatoria | `ADM-01`, `ADM-02` |
| D9 notificaciones | `OPS-03`, `INT-05` |
| D10 logo y colores | Ajuste de panel, sin tarea propia: se hace al tocar el tema |
| #3 zona horaria | `SEC-01` |
| #4 autorización estricta | `SEC-06` |
| #5 autoría de firma | `SEC-08` |
| #6 estados por acciones | `AGENDA-03` |
| #8 bitácora | `SEC-09`, `DER-02` |
| #10 perfil | `SEC-05` |
| #11 pruebas transaccionales | `BASE-03` |
| #17 horarios | `AGENDA-01`, `AGENDA-02` |
| #18 MFA | `SEC-04` |
| #19 recepción | `SEC-07`, `AGENDA-06` |
| #20, #21 check-in y navegación | `AGENDA-06`, `OPS-04` |
| #22 estados de cita | `AGENDA-03` |
| #23 consulta guiada | `HCE-01` |
| #24 signos | `HCE-02` |
| #25 órdenes | `HCE-03` |
| #26 rendimiento y datos seguros | `OPS-05`, `OPS-04` |
| #27 escritorio | `OPS-01` |
| #28 estados vacíos | `OPS-01` (mensajes y vacíos de los listados que se toquen) |
| #29 avisos | `OPS-03` |
| #36–#40 multi-sede y caja | `MULTI-*`, `FIN-01`, `FIN-02` |
| #42–#51 cumplimiento | `SEC-09`–`SEC-12`, `HCE-05`, `DER-01`, `FIN-05`, `INT-01`–`INT-03` |

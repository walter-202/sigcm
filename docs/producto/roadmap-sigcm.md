# Roadmap y guía técnica — SIGCM

**Este documento sustituye al informe «Roadmap y guía sigcm»** (PDF escaneado de 12 páginas, 01/12/2026, hora de Bolivia). Se transcribe y ordena aquí todo lo que el informe aporta: decisiones, principios, lógica por módulo, guía Filament 5, UX por rol y matriz normativa. **No es necesario abrir el PDF para trabajar.**

- **Backlog accionable:** [backlog-sigcm.md](./backlog-sigcm.md) (tareas, dependencias y criterios de aceptación, sin fechas).
- **Alcance funcional vigente:** [README principal](../../README.md).
- **Modelo de datos:** [modelo entidad–relación v1](../arquitectura/modelo-entidad-relacion-v1.md).

> ⚠️ **No es asesoría legal ni tributaria.** La matriz normativa orienta el diseño a partir de normas públicas. Antes de atender pacientes reales, la validan un abogado y un contador. Donde el informe no verificó un número de artículo, se indica.

> 📌 **Sobre las fases:** el informe las fechaba por trimestre. Aquí se convierten en **etapas de capacidad con criterio de salida**: se avanza cuando la etapa anterior está terminada y verificada, no cuando llega una fecha. El orden y las dependencias son los del informe; la duración la marca el trabajo real.

> **Nota de estado (diciembre 2026):** Este roadmap conserva el histórico de decisiones D1–D10. Al corte actual ya están implementados multi-sede, catálogo de servicios, cobros/QR/caja diaria (`packages/cobros/*`), consulta guiada por pasos, signos vitales con trigger PG17, MFA configurable con opción *Configurar más tarde*, endurecimiento HTTP/sesión/rol `sigcm_app` (`#47`), auditoría técnica `#111` (Bloques 1–4) y CI completo en `.github/workflows/ci.yml`. Ver [README](../../README.md) y [guía operativa](../operacion/despliegue-y-seguridad.md).

---

## 1. Decisiones del producto (D1–D10)

Decisiones tomadas por el responsable del proyecto. Cada una se implementa como **ajuste configurable con valor por defecto**, no como código rígido.

| # | Decisión | Implementación |
|---|---|---|
| D1 | Pagos y caja en alcance; varias sedes de una misma empresa | `sites` + `site_id`; tenancy de Filament + RLS; **antes** de cobros |
| D2 | Slots configurables (30 o 45 min) | Plantillas por médico/sede/servicio con `slot_minutes` |
| D3 | Estado «vencida», corregible | Job con tolerancia configurable; corrección con motivo y bitácora |
| D4 | Recepción ve alergias | Solo lectura de alergias activas |
| D5 | `super_admin` firma por un médico vía Shield | Permiso `sign_on_behalf`; queda `signed_by_user_id` |
| D6 | MFA configurable por rol | Ajuste `mfa_required_roles`, vacío al inicio |
| D7 | Contraseña al firmar, configurable | Ajuste `require_password_on_sign`, por defecto sí |
| D8 | Obligatorios: CI o pasaporte, nombre, celular | Resto opcional; sexo y nacimiento recomendados |
| D9 | Notificaciones configurables, primero internas | `databaseNotifications`; correo/WhatsApp en etapa 3 |
| D10 | Logo y colores actuales | Ajustes `brandLogo` y `colors` |

**Consecuencia de orden:** D1 obliga a que la multi-sede exista en el modelo antes de construir caja, facturación y reportes por sede. Hacerlo al final implicaría rehacer 7 recursos, policies, vistas SQL y DCL.

---

## 2. Visión y principios

SIGCM es el sistema clínico-administrativo de un centro con varias sedes: hace todo lo que hace `clinic`, con integridad de datos en el motor que `clinic` no tiene y pantallas más rápidas por rol.

1. **Reglas en PostgreSQL 17:** `CHECK`, `EXCLUDE`, `FK RESTRICT`, triggers; PHP valida para la UX.
2. **Nada se borra del expediente:** borrado lógico, enmiendas y bitácora append-only.
3. **Estados por acciones, nunca por campos de formulario** (#6).
4. **Mínimo privilegio:** Policies + Shield + `strictAuthorization()`; usuario de BD sin ser dueño.
5. **Multi-sede desde el modelo:** `site_id NOT NULL`, tenancy y RLS.
6. **Tiempo y dinero correctos:** `TIMESTAMPTZ`, `America/La_Paz`, montos en centavos.
7. **Configurable antes que codificado:** D2–D9 en ajustes.
8. **Estándares en los datos:** CIE-10, LOINC, compatible con FHIR R4.
9. **Seguro por defecto:** sin seeders demo en producción, verificación local obligatoria, meta OWASP ASVS 5.0 nivel 2.

---

## 3. Etapas de capacidad

El informe definía cuatro fases fechadas. Se conservan sus objetivos y se sustituye la fecha por un **criterio de salida verificable**.

| Etapa | Nombre | Objetivo | Criterio de salida | Issues del informe |
|---|---|---|---|---|
| **0** | Seguro para producción | Usar SIGCM con pacientes reales sin riesgo legal ni pérdida de información | Respaldo y restauración probados; sesión, MFA y contraseñas endurecidas; zona horaria y auditoría correctas; suite y Pint verdes en local | #2, #3, #4, #5, #11, #42, #46, #47 |
| **1** | Paridad con clinic | Toda la operación diaria de la clínica en SIGCM | Recepción, médico y caja operan sin volver a `clinic`; multi-sede activa; consentimiento y retención implementados | #6, #8, #10, #17–#23, #36–#40 |
| **2** | Superación | Mejor que clinic para médico y recepción | Consulta guiada, signos con rangos, órdenes con catálogo, caja con QR, escritorio por sede, derechos del paciente | #24–#29, #44, #45, #48, #51 |
| **3** | Madurez | Interoperar, abrir canales y verificar | CIE-10/LOINC/FHIR, portal del paciente, notificaciones externas, registro de tratamientos e incidentes | #49, #50, ADM-10, D9 |

> El PDF recortó el texto de la columna «Objetivo»; los objetivos se reconstruyen desde el top 5 de brechas, la tabla de módulos y la guía del agente del mismo informe.

**Regla de avance:** una etapa no se abre porque la anterior «ya casi está», sino porque su criterio de salida está cumplido y probado. El detalle tarea por tarea vive en el [backlog](./backlog-sigcm.md).

---

## 4. Dependencias entre bloques

```text
#3 Zona horaria ──► #17 Horarios y slots ──► #19 / #9 REC-04 RN-05
#5 Autoría de firma ──► #22 #23 #25 #48
#2 + #10 ──► #18 MFA
#36 Multi-sede ──► #37 a #40 ──► FIN-05 / #51 SIAT
#8 Bitácora ──► #44 ──► #45
#42 Respaldo ══bloquea══► Pacientes reales
```

Lectura práctica:

- **#42 es compuerta dura:** sin respaldo, documentos persistentes y restauración probada no se atienden pacientes reales.
- **Multi-sede (#36) es compuerta estructural:** todo lo operativo (agenda, caja, facturas) cuelga de la sede.
- **Zona horaria (#3) precede a horarios (#17):** calcular slots con `UTC` produce citas desplazadas cuatro horas.
- **Autoría de firma (#5) precede a consulta, órdenes, recetas y documentos:** sin autor no hay trazabilidad legal.

---

## 5. Guía técnica Filament 5

| Dato | Valor |
|---|---|
| Versión de referencia del informe | `filament/filament` 5.12.3 (30/11/2026) |
| Versión instalada en SIGCM | 5.11.4 — **no actualizar sin aprobación** |
| Plugins en uso | Shield 4.3, guava/calendar 3.2, apex-charts 5.1, excel 4.1, spotlight 2.1 |
| Añadir (cuando la tarea lo pida) | `spatie/laravel-settings` + plugin oficial de Filament; generador de PDF |
| Paneles | `/admin` con la sede como tenant; `/portal` para pacientes en etapa 3 |

| Necesidad | Función nativa v5 | Issue |
|---|---|---|
| Multi-sede | `->tenant(Site::class)`, `HasTenants`, `canAccessTenant`, `tenantMiddleware` | #36 |
| MFA | `multiFactorAuthentication([AppAuthentication::make()->recoverable()])`, requerido por rol | #18 |
| Perfil | `->profile()` pidiendo contraseña actual | #10 |
| Autorización | `->strictAuthorization()` | #4, #5 |
| Consulta | `Wizard`, `Tabs`, `Repeater->table()` | #23 |
| Avisos | `->databaseNotifications()` | #29 |
| Datos seguros | `->databaseTransactions()`, `->unsavedChangesAlerts()` | #26 |
| Navegación | `->spa()`, búsqueda global con atributos propios | #21, #26 |
| Escritorio | Widgets con `HasFiltersForm` por sede y fecha | #27 |
| Mensajes | `Callout` y estados vacíos (no `Placeholder`) | #28 |

### Convenciones y rendimiento

- **Esquemas separados por recurso:** `PatientForm`, `PatientsTable`, `PatientInfolist`.
- **Transiciones como Actions** que llaman a `SigcmDatabaseService` dentro de una transacción.
- La tenancy de Filament **solo cubre consultas de recursos**: widgets, selects y exportaciones hay que filtrarlos a mano; **RLS es la segunda barrera**.
- Paciente y expediente son **de la empresa** (`isScopedToTenant = false`); agenda, caja y facturas son **de la sede**.
- En despliegue: `filament:optimize`, `icons:cache`, OPcache.
- Eager loading en `modifyQueryUsing`, índices por filtro, `pg_trgm` para nombres, 25 filas por página.
- **Colas** para PDF, notificaciones, SIAT y banco; nunca dentro del request.

---

## 6. Pruebas y verificación local

- **Objetivo del informe:** Pest 4 + `pest-plugin-livewire`, corriendo las 43 pruebas PHPUnit existentes al redactarlo (hoy son 54) sin reescribirlas.
- **Decisión de este repositorio:** **mantener PHPUnit 12** y no introducir Pest. El valor está en las pruebas, no en el runner; migrar añade riesgo sin beneficio funcional.
- Base `sigcm_test` creada con los scripts SQL de `sql/`, migraciones y seeder; **cada prueba en transacción** (#11). Comando en el README.
- Patrón de prueba de UI: `livewire(CreatePatient::class)->fillForm([...])->call('create')->assertHasNoFormErrors()`, `assertCanSeeTableRecords`, `callAction`.
- Matriz de permisos por rol y recurso, y **prueba de aislamiento por sede** cuando exista tenancy.

**Sin integración continua:** GitHub Actions resulta escaso para el proyecto, así que el workflow se descartó. La puerta de calidad es local y obligatoria: `php artisan test` y `vendor/bin/pint --test` antes de cada integración. El detalle está en `BASE-03`, `BASE-04` y `BASE-02` del [backlog](./backlog-sigcm.md).

---

## 7. Lógica de negocio por módulo

| Módulo | Hoy en SIGCM | Meta |
|---|---|---|
| Agenda / slots | `EXCLUDE` por médico; sin horarios; acepta pasado | Plantillas por médico/sede/servicio, slots y detección de huecos |
| Estados de cita | El formulario salta el flujo (estado editable) | `pendiente → confirmada → … → cancelada / vencida`, solo por acciones |
| Admisión | Sin sexo, sin celular obligatorio | CI o pasaporte + nombre + celular; sexo y nacimiento recomendados |
| Consulta / HCE | SOAP, firma inmutable, **sin autor** | Consulta guiada, firma con autor y contraseña, enmiendas trazables |
| Órdenes | Órdenes e informes con revisión | Catálogo LOINC y rangos de referencia |
| Recetas | Inmutables, sustitución encadenada | Plantillas y PDF verificable |
| Facturación SIAT | No existe | Factura sector 17 Hospitales/Clínicas por sede |
| Pagos Baneco QR | No existe | QR por cobro y webhook con estado |
| Caja | No existe | Apertura, movimientos, cierre y arqueo |
| Multi-sede | No existe | Paciente compartido; agenda y caja por sede |
| Reportes | Gráficos básicos | Producción, ausentismo y ocupación por sede |

### Lo que `clinic` hizo mal y SIGCM no debe repetir

- Cascadas que borran historia (#111).
- Sobreventa de cupos por concurrencia (#112).
- Fuga de datos entre clínicas en API/MCP (#83, #109).
- Estado editable libre en formularios (#74).
- Citas vencidas que nunca se cierran (#114).

---

## 8. UI/UX por rol

| Rol | Pantallas y flujo | Issues |
|---|---|---|
| **Recepción** | Pantalla «Hoy» por sede, check-in en un clic, alta rápida, búsqueda por CI/nombre/celular, alergias en lectura, cobro en el mismo flujo | #19, #20, #21, #4, #38 |
| **Médico** | «Mis pacientes de hoy», borradores, consulta por pasos con antecedentes, signos con rangos, firma con resumen | #22, #23, #24, #25 |
| **Caja (rol nuevo)** | Apertura y cierre, cobros pendientes, QR con estado en vivo, reimpresión, arqueo | #39, #40 |
| **Administrador** | Clúster Configuración (sedes, médicos, horarios, servicios, ajustes D2–D9), bitácora con diferencias, escritorio por sede | ADM-05, ADM-07, #27 |
| **Paciente (etapa 3)** | Portal con citas, resultados liberados y documentos verificables | ADM-10 |
| **Todos** | Móvil a 390 px, textos en español, estados vacíos, filtros persistentes, meta WCAG 2.2 AA | #16, #15, #28 |

---

## 9. Cumplimiento normativo

### Obligatorio en Bolivia

- Constitución Política del Estado, **Ley 3131** y **DS 28562**, **Norma Técnica del Expediente Clínico (RM 0090/2008)**, **Código de Ética**, **Ley 164** y **DS 1793**, normativa **SIN/SIAT**.
- Bolivia **aún no tiene ley general de datos personales**: el **PL-538/2025-2026** sigue en trámite. Rigen el art. 21.2 de la CPE y la acción de protección de privacidad (arts. 130–131).

### Referencias de buena práctica (no obligatorias en Bolivia)

- **HIPAA**, **GDPR**, **ISO 27001/27799**, **OWASP ASVS**, **HL7 FHIR** y **CIE/LOINC** orientan el diseño. La reforma de la HIPAA Security Rule no está finalizada.
- **IEC 62304** y **MDR (UE) 2017/745** normalmente no aplican: una HCE administrativa no es software de dispositivo médico. Cambiaría con cálculo de dosis, alertas diagnósticas o IA clínica.

### Retención

- **Norma Técnica art. 31:** conservación indefinida en archivo.
- **Código de Ética art. 135:** al menos 5 años desde la última atención.
- **Recomendación:** no borrar nunca datos clínicos; archivo pasivo y borrado lógico.

---

## 10. Matriz requisito → control → brecha → issue

La matriz original tiene cinco columnas (requisito → control → estado → brecha → issue). En el PDF las tres últimas quedaron **cortadas por el ancho de página**. Se transcriben norma y requisito; la columna **«Control en SIGCM» es propuesta de este repositorio**, no texto literal del informe. Son 23 filas: 9 de Bolivia y 14 internacionales.

| Norma | Requisito | Control en SIGCM (propuesta) | Issue |
|---|---|---|---|
| CPE art. 21.2; Ley 3131 arts. 3 d), 12 k), 13 | Confidencialidad y secreto médico | Acceso por rol y por sede; RLS; sin datos clínicos en logs | #2, #4 |
| Ley 3131 art. 17 | Revelar solo en los casos tasados por ley | Divulgaciones registradas con motivo y autorizante | #45 |
| Ley 3131 art. 10; DS 28562 art. 12 | Expediente bajo custodia de la institución | Custodia en servidor con backups y auditoría; sin borrado físico | #42, #46 |
| Código de Ética arts. 129–130; Ley 164 art. 87 | Historia firmada por el responsable de la atención | `signed_by_user_id` + permiso `sign_on_behalf` | #5 |
| Ley 164 art. 78; DS 1793 arts. 33–34; DS 5519 | Validez plena solo con firma digital certificada | Firma electrónica con hash y código de verificación; firma digital opcional | #48 |
| Ley 3131 arts. 10 c), 12 d) e i); DS 28562 art. 14; Código de Ética arts. 20–21, 25 | Consentimiento informado | Registro de consentimiento, rechazo y versión del documento | #43 |
| Norma Técnica arts. 28–32; Código de Ética art. 135 | Cierre, conservación y archivo del expediente | Cierre por firma; archivo pasivo; retención indefinida | #46 |
| Código de Ética arts. 132–133; CPE arts. 130–131 | Copia del expediente y confidencialidad | Solicitud de copia registrada y entregada con trazabilidad | #45 |
| SIN/SIAT: RND 102100000011; sector 17 | Factura de Hospitales/Clínicas | Facturación SIAT por sede, en cola | #51 |
| HIPAA 164.312(a)(1) | Usuario único, cierre automático de sesión | Sesión con expiración, un usuario por persona, sin cuentas compartidas | #47 |
| HIPAA 164.312(b), (c)(1), (d) | Auditoría, integridad y autorización | `audit_events` + triggers append-only + policies | #8 |
| HIPAA 164.308(a)(1)(ii)(A), (a)(7) | Análisis de riesgos y plan de contingencia | Registro de riesgos y respaldo con restauración probada | #42, #50 |
| HIPAA 164.502(b), 164.524, 164.526 | Mínimo necesario; acceso y enmienda | Policies por recurso; enmiendas append-only; acceso mínimo por rol | #4, #8 |
| GDPR art. 9 (9.2.h, 9.3) | Base legal para datos de salud | Consentimiento informado y registro de finalidad | #43 |
| GDPR arts. 5.1.f, 25, 32 | Seguridad y privacidad por diseño | RLS, mínimo privilegio, cifrado en tránsito | #47 |
| GDPR arts. 30, 33, 35 | Registro de tratamientos, brechas y evaluación de impacto | Registro de tratamientos e incidentes | #50 |
| ISO/IEC 27001:2022 A.5.15, 8.2, 8.5 | Acceso, privilegios y autenticación | RBAC + MFA por rol + revisión de accesos | #18 |
| ISO/IEC 27001:2022 A.8.13, 8.15, 8.16 | Backups, registros y monitoreo | Respaldo verificado, bitácora y monitoreo de errores | #42 |
| ISO/IEC 27001:2022 A.8.25–8.32 | Desarrollo seguro y pruebas | Verificación local obligatoria, revisión de PR, pruebas de permisos | #11 |
| ISO 27799:2025 | Controles de seguridad para información de salud | Conjunto anterior aplicado al dominio clínico | — |
| OWASP ASVS 5.0.0 nivel 2 | Autenticación, sesión y control de acceso | Meta de verificación del panel y de la API | #47 |
| HL7 FHIR R4 (4.0.1) / R5 (5.0.0) | Interoperabilidad | Export FHIR R4 de pacientes, encuentros y resultados | #49 |
| CIE-10 (SNIS) / CIE-11 / LOINC / SNOMED CT | Codificación clínica | Catálogos CIE-10 y LOINC en diagnósticos y órdenes | #49 |

---

## 11. Top 5 brechas regulatorias

1. **Continuidad del expediente (#42):** BD de Render gratuita que expira a los 30 días sin backups y documentos en disco efímero. *Ley 3131 art. 10; Norma Técnica art. 31.*
2. **Confidencialidad (#2, #4, #18):** credenciales demo públicas restauradas en cada arranque, recepción con datos clínicos, sin MFA. *Ley 3131 arts. 3 d) y 13.*
3. **Autoría e integridad de la firma (#5, #48):** cualquiera firma por otro; sin hash ni firma digital. *Código de Ética arts. 129–130; Ley 164 arts. 78 y 87.*
4. **Consentimiento informado (#43):** sin registro de consentimiento, rechazo ni información firmada. *Ley 3131 arts. 10 c) y 12; DS 28562 art. 14.*
5. **Trazabilidad y derechos del paciente (#8, #44, #45):** sin registro de lecturas, sin copia ni rectificación. *Código de Ética arts. 132–133; CPE art. 130.*

---

## 12. Cómo se trabaja cada issue

Guía para cualquier agente o desarrollador externo:

1. **Elegir** solo issues marcados `agent-ready`, en el orden de la etapa vigente y respetando dependencias.
2. **Ramificar:** una rama por issue, `feat/<número>-<slug>`; `[Lote]` en un PR con un commit por punto.
3. **Implementar:** si depende de una decisión, usar el ajuste configurable con el valor por defecto de la tabla D1–D10.
4. **Abrir PR en borrador:** `Closes #N`, en español, con capturas antes/después y la definición de hecho. **No fusionar a `main`.**

### Definición de hecho

- [ ] Prueba nueva que falla antes y pasa después, incluido el caso prohibido (403 o error de BD).
- [ ] `php artisan test` y `vendor/bin/pint --test` verdes en local.
- [ ] Esquema solo en migración nueva; tabla nueva con trigger de auditoría, FK `RESTRICT` y `site_id` si es operativa.
- [ ] Policy y permiso Shield para cada recurso o acción; probado con los tres roles.
- [ ] Español, `d/m/Y`, hora de Bolivia, montos en centavos.
- [ ] Sin secretos, sin `.env`, sin datos reales de pacientes en pruebas ni capturas.
- [ ] `README.md` o `docs/` al día si cambia el despliegue o la configuración.

---

## 13. Issues de cumplimiento (#42–#51)

Creados el 01/12/2026 en `walter-202/sigcm` con las etiquetas `cumplimiento`, `agent-ready` y su prioridad; listados en la épica [#12](https://github.com/walter-202/sigcm/issues/12#issuecomment-7315575518).

| Issue | Prioridad | Título | Etapa |
|---|---|---|---|
| #42 | P0 | Respaldo y continuidad: backups, documentos persistentes, restauración probada | 0 |
| #43 | P1 | Consentimiento informado, rechazo de tratamiento e información con firma | 1 |
| #44 | P1 | Registro de lecturas de la HCE y acceso de emergencia con motivo | 2 |
| #45 | P1 | Derechos del paciente: copia, rectificación y registro de divulgaciones | 2 |
| #46 | P1 | Retención y archivo: sin borrado físico, archivo pasivo y especial | 1 |
| #47 | P1 | Endurecimiento: sesión, cabeceras, TLS a la BD, usuario sin privilegios de dueño | 0 |
| #48 | P2 | Integridad de documentos: hash, código de verificación, firma digital opcional | 2 |
| #49 | P2 | CIE-10, LOINC y export HL7 FHIR R4 | 3 |
| #50 | P2 | Registro de tratamientos, análisis de riesgos e incidentes | 3 |
| #51 | P2 | Facturación SIAT sector 17 Hospitales/Clínicas por sede | 2 |

---

## 14. Issues #1–#41: qué dice el informe

El PDF **no tabula** los issues #1–#41; solo los menciona al pasar y remite a la épica #12 de GitHub. Lo que el informe sí deja documentado:

| Issue | Tema | Dónde aparece |
|---|---|---|
| #2, #10 | Credenciales y perfil; base del MFA | Dependencias; brecha de confidencialidad |
| #3 | Zona horaria | Dependencias; `config/app.php` en UTC |
| #4, #5 | Autorización estricta y autoría de firma | Guía Filament; brecha de firma |
| #6 | Estados por acciones, nunca por campo | Principios; módulo de citas |
| #8 | Bitácora | Dependencias; brecha de trazabilidad |
| #9, #19 | REC-04 / RN-05; recepción y alergias | Dependencias; UX por rol |
| #11 | Pruebas transaccionales | Pruebas y CI |
| #15, #16, #28 | Accesibilidad, móvil, estados vacíos | UX por rol |
| #17 | Horarios y slots | Dependencias; módulo de agenda |
| #18 | MFA | Dependencias; guía Filament |
| #20, #21 | Check-in y navegación/SPA | UX por rol |
| #22, #23, #24, #25 | Estados de cita, consulta guiada, signos, órdenes | Módulos; UX por rol |
| #26, #27, #29 | Datos seguros, escritorio por sede, avisos | Guía Filament |
| #36 | Multi-sede | Dependencias; D1 |
| #37–#40 | Sedes, agenda y caja | Dependencias; UX por rol |
| #83, #109, #111, #112, #114, #74 | Errores de `clinic` que no se repiten | Módulo de citas y consultas |

Para el detalle de cada uno hay que leer la épica #12 en GitHub; el PDF no lo contiene.

---

## 15. Límites de esta fuente

- **Tablas anchas recortadas:** la tabla de etapas (columna «Objetivo»), la de módulos (columna «Meta») y la matriz normativa (columnas «Control», «Estado», «Brecha» e «Issue») se ven cortadas a la derecha en el PDF original. Lo transcrito aquí es lo visible.
- **Issues #1–#41:** solo referenciados, no tabulados (§14).
- **Norma Técnica:** es un PDF escaneado; el informe verificó los arts. 28–34 por su índice y resumen, no artículo por artículo. Tampoco verificó la RND 102100000011 artículo por artículo.
- **No es asesoría legal ni tributaria** (§ aviso inicial).

---

## 16. Fuentes del informe

**Bolivia**

- [Ley 3131 del Ejercicio Profesional Médico](https://www.gacetaoficialdebolivia.gob.bo/) (arts. 3, 10, 12, 13, 17) — Gaceta Oficial.
- DS 28562, reglamento de la Ley 3131 (arts. 12, 14) — Lexivox.
- Norma Técnica para el Manejo del Expediente Clínico (2008) — Ministerio de Salud.
- Código de Ética y Deontología Médica (arts. 20–25, 128–136) — Ministerio de Salud.
- [Constitución 2009](https://www.tcpbolivia.bo/) (arts. 21.2, 130, 131) — TCP Bolivia.
- Ley 164 (arts. 78, 87) y DS 1793 (arts. 33–34) — AGETIC.
- DS 5519: AGETIC asume la certificación digital de ADSIB.
- [PL-538/2025-2026 Protección de Datos Personales](https://www.diputados.bo/) — Cámara de Diputados.
- [SIAT: tipos de documento, sector 17 Hospitales/Clínicas](https://siatinfo.impuestos.gob.bo/) — Impuestos Nacionales.

**Internacionales**

- [HIPAA Security Rule, 45 CFR 164 Subpart C](https://www.ecfr.gov/) — eCFR.
- [GDPR, Reglamento (UE) 2016/679](https://eur-lex.europa.eu/) — EUR-Lex.
- [ISO 27799:2025](https://www.iso.org/) — ISO.
- [OWASP ASVS 5.0.0](https://owasp.org/) — OWASP.
- [HL7 FHIR: versiones publicadas](https://hl7.org/fhir/) — HL7.
- [Render: límites del plan gratuito](https://render.com/) — Render.

**Documentación técnica**

- [Panel configuration](https://filamentphp.com/docs/5.x/panel-configuration), [Multi-factor authentication](https://filamentphp.com/docs/5.x/security/multi-factor-authentication), [Tenancy](https://filamentphp.com/docs/5.x/tenancy), [Wizards](https://filamentphp.com/docs/5.x/schemas/wizards), [Database notifications](https://filamentphp.com/docs/5.x/notifications/database-notifications), [Testing](https://filamentphp.com/docs/5.x/testing), [Deployment](https://filamentphp.com/docs/5.x/deployment), [Upgrade guide](https://filamentphp.com/docs/5.x/upgrade-guide) — Filament 5.

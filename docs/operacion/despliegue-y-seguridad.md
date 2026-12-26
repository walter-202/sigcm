# Guía operativa: despliegue, seguridad y continuidad

> Documento de operación para entornos de staging y producción de **SIGCM** (`#47`, `#111` Bloque 4).

## 1. Variables obligatorias en producción

- `APP_ENV=production`, `APP_DEBUG=false`, `LOG_LEVEL=warning`, `APP_KEY=base64:...` (**obligatorio**: el contenedor aborta si falta en producción).
- `APP_TIMEZONE=America/La_Paz`, `DB_TIMEZONE=America/La_Paz` (las columnas temporales usan `TIMESTAMPTZ`).
- `DB_SSLMODE=require` (conexión cifrada hacia PostgreSQL 17).
- `SESSION_DRIVER=database`, `SESSION_LIFETIME=30`, `SESSION_ENCRYPT=true`, `SESSION_SECURE_COOKIE=true`.
- `ADMIN_EMAIL` / `ADMIN_PASSWORD`: se inyectan solo en la primera tarea de preparación (`SIGCM_ROLE=release`) para `php artisan sigcm:create-admin --no-interaction` (no existen credenciales demo en producción).
- `DB_ASISTENTE_PASSWORD`: contraseña del rol de lectura restringida `asistente_clinica_web`.

## 2. Separación de roles en PostgreSQL 17 (`#47`)

- **Migraciones / DDL:** ejecutar la tarea `release` con el usuario dueño del esquema. Esta tarea incluye `php artisan migrate --force`.
- **Tráfico web, colas y scheduler:** usar el rol limitado `sigcm_app` creado con [`sql/03_rol_aplicacion_minimos_privilegios.sql`](../../sql/03_rol_aplicacion_minimos_privilegios.sql) (permisos DML + ejecución de procedimientos, sin `CREATE` en `public` ni propiedad de tablas):

```bash
psql "$OWNER_DATABASE_URL" -v ON_ERROR_STOP=1 -f sql/03_rol_aplicacion_minimos_privilegios.sql
echo "ALTER ROLE sigcm_app PASSWORD :'pwd';" | psql "$OWNER_DATABASE_URL" -v ON_ERROR_STOP=1 -v pwd="$DB_APP_ROLE_PASSWORD"
```

## 3. Modos del contenedor (`docker/entrypoint.sh`)

La misma imagen admite una tarea puntual y tres procesos supervisados.

| `SIGCM_ROLE` | Proceso | Control |
|---|---|---|
| `release` | Migraciones, sincronización de roles y alta opcional del primer administrador | Exigir código de salida 0 antes de actualizar réplicas |
| `web` (por defecto) | PHP-FPM y Nginx | HTTP `/up` en el puerto de la instancia |
| `worker` | `php artisan queue:work --sleep=3 --tries=3 --backoff=10 --timeout=90 --max-time=3600` | Presencia de `php artisan queue:work` |
| `scheduler` | `php artisan schedule:work` | Presencia de `php artisan schedule:work` |

### Orden de publicación

Antes del arranque, montar el volumen persistente privado compartido por web y trabajadores. `SIGCM_PRIVATE_ROOT` define su ruta absoluta fuera del directorio público y por defecto apunta a `storage/app/private`. Al cambiar la ruta, verificar previamente el acceso a los archivos existentes y sus huellas. El arranque no copia archivos ni los incluye en la imagen. Probar la recuperación del volumen junto con la de PostgreSQL en un entorno aislado.

1. Confirmar un punto de restauración y compatibilidad del esquema con la versión anterior. Serializar publicaciones en el orquestador. Ejecutar una sola tarea `release` por versión con la imagen que usarán las réplicas. Si falla, detener la publicación y revisar el estado de las migraciones antes de repetirla.
2. Aplicar o verificar los permisos del rol limitado. Arrancar `web`, `worker` y una única instancia `scheduler` con ese rol y la misma configuración de cola, caché compartida y almacenamiento persistente. Reiniciar los procesos de consola al publicar una nueva imagen.
3. Comprobar la salud por rol y el acceso a PostgreSQL y archivos con datos sintéticos en un entorno de ensayo. Verificar que una segunda réplica web puede arrancar sin DDL ni sincronización de roles.

**Compatibilidad.** Solo `APP_ENV=local` y `APP_ENV=development` conservan la preparación automática al iniciar `web`. El perfil web de ejemplo con cola `sync` y disco efímero requiere configurar la fase `release` antes de actualizar. Por sí solo no inicia los servicios de segundo plano ni proporciona continuidad de archivos.

### Supervisión y recuperación de procesos

- Configurar el supervisor para reiniciar el worker también tras su salida normal a los 3.600 s y conceder más de 90 s al apagado ordenado. Usar `QUEUE_CONNECTION=database` y `DB_QUEUE_RETRY_AFTER=120` como base. La reserva debe exceder el mayor timeout de los trabajos, incluyendo los personalizados. En SQS revisar la visibilidad de la cola.
- Verificar cada rol con `/usr/local/bin/entrypoint.sh --healthcheck`. El control de procesos solo comprueba que siguen vivos. Supervisar además antigüedad de los trabajos pendientes, `php artisan queue:failed`, errores de procesamiento de avisos y última ejecución exitosa de cada tarea. Alertar si se pierden dos intervalos consecutivos. Asignar un responsable y probar en ensayo la caída de cada proceso.
- Contrastar `php artisan schedule:list` con la configuración. Se esperan `cobros:poll` y `waitlist:process` cada minuto si están habilitados, `sigcm:cerrar-citas-vencidas` cada 15 minutos y `sigcm:notificar-borradores-sin-firmar` cada hora. Antes de repetir una operación de cobro, verificar su estado y conciliar el resultado para evitar duplicados.

## 4. Controles HTTP y de autenticación activos

- **Cabeceras de seguridad:** `SecurityHeaders` (middleware Laravel) y `docker/nginx.conf.template` añaden `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy`, `Permissions-Policy`, `Content-Security-Policy` y `Strict-Transport-Security` bajo HTTPS.
- **Sesión:** cifrada, cookie `HttpOnly` + `Secure` + `SameSite=lax`, cierre por inactividad tras `SESSION_LIFETIME` minutos (`EnforceSessionIdleTimeout`).
- **Inicio de sesión:** bloqueo temporal al 6.º intento fallido por usuario+IP (`LoginPage`) con registro automático en `audit_events` (`action = login_rate_limited`).
- **MFA:** configurable por rol en **Configuración → Seguridad y firma**; en producción desactivar `allow_mfa_deferral` para impedir posponer el enrolamiento.
- **Salud web.** El endpoint `/up` verifica el arranque de Laravel. Comprobar por separado las dependencias y el progreso de los procesos de consola.

## 5. Respaldo y restauración (procedimiento base)

```bash
# Respaldo lógico comprimido (con rol dueño o de solo lectura con acceso completo)
pg_dump --format=custom --no-owner --file="sigcm-$(date -u +%Y%m%dT%H%M%SZ).dump" "$DATABASE_URL"

# Restauración verificada en una base limpia de prueba
createdb db_sigcm_restore_test
pg_restore --no-owner --exit-on-error --dbname="db_sigcm_restore_test" sigcm-*.dump
```

# Guía operativa: despliegue, seguridad y continuidad

> Documento de operación para entornos de staging y producción de **SIGCM** (`#47`, `#111` Bloque 4).

## 1. Variables obligatorias en producción

- `APP_ENV=production`, `APP_DEBUG=false`, `LOG_LEVEL=warning`, `APP_KEY=base64:...` (**obligatorio**: el contenedor aborta si falta en producción).
- `APP_TIMEZONE=America/La_Paz`, `DB_TIMEZONE=America/La_Paz` (las columnas temporales usan `TIMESTAMPTZ`).
- `DB_SSLMODE=require` (conexión cifrada hacia PostgreSQL 17).
- `SESSION_DRIVER=database`, `SESSION_LIFETIME=30`, `SESSION_ENCRYPT=true`, `SESSION_SECURE_COOKIE=true`.
- `ADMIN_EMAIL` / `ADMIN_PASSWORD`: se usan solo en el primer arranque para `php artisan sigcm:create-admin --no-interaction` (no existen credenciales demo en producción).
- `DB_ASISTENTE_PASSWORD`: contraseña del rol de lectura restringida `asistente_clinica_web`.

## 2. Separación de roles en PostgreSQL 17 (`#47`)

- **Migraciones / DDL:** ejecutar `php artisan migrate --force` con el usuario dueño del esquema.
- **Tráfico web, colas y scheduler:** usar el rol limitado `sigcm_app` creado con [`sql/03_rol_aplicacion_minimos_privilegios.sql`](../../sql/03_rol_aplicacion_minimos_privilegios.sql) (permisos DML + ejecución de procedimientos, sin `CREATE` en `public` ni propiedad de tablas):

```bash
psql "$OWNER_DATABASE_URL" -v ON_ERROR_STOP=1 -f sql/03_rol_aplicacion_minimos_privilegios.sql
echo "ALTER ROLE sigcm_app PASSWORD :'pwd';" | psql "$OWNER_DATABASE_URL" -v ON_ERROR_STOP=1 -v pwd="$DB_APP_ROLE_PASSWORD"
```

## 3. Modos del contenedor (`docker/entrypoint.sh`)

El mismo `Dockerfile` soporta tres procesos mediante `SIGCM_ROLE`:

| `SIGCM_ROLE` | Proceso | Uso |
|---|---|---|
| `web` (por defecto) | Migraciones + `RolesAndPermissionsSeeder` + `php-fpm` + `nginx` | Panel `/admin`, rutas de impresión y webhooks |
| `worker` | `php artisan queue:work --sleep=3 --tries=3 --timeout=90 --max-time=3600` | Jobs de exports y webhooks cuando `QUEUE_CONNECTION=database` |
| `scheduler` | `php artisan schedule:work` | `sigcm:cerrar-citas-vencidas` y `cobros:poll` |

> En Render `plan: free` el sistema de archivos es efímero y corre con `QUEUE_CONNECTION=sync`. Para clínica real con documentos adjuntos y comprobantes, usar almacenamiento persistente (S3/R2 o disco persistente), `QUEUE_CONNECTION=database` y servicios dedicados para `worker` y `scheduler`.

## 4. Controles HTTP y de autenticación activos

- **Cabeceras de seguridad:** `SecurityHeaders` (middleware Laravel) y `docker/nginx.conf.template` añaden `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy`, `Permissions-Policy`, `Content-Security-Policy` y `Strict-Transport-Security` bajo HTTPS.
- **Sesión:** cifrada, cookie `HttpOnly` + `Secure` + `SameSite=lax`, cierre por inactividad tras `SESSION_LIFETIME` minutos (`EnforceSessionIdleTimeout`).
- **Inicio de sesión:** bloqueo temporal al 6.º intento fallido por usuario+IP (`LoginPage`) con registro automático en `audit_events` (`action = login_rate_limited`).
- **MFA:** configurable por rol en **Configuración → Seguridad y firma**; en producción desactivar `allow_mfa_deferral` para impedir posponer el enrolamiento.
- **Salud:** endpoint `/up` monitoreado por `HEALTHCHECK` en `Dockerfile` y `healthCheckPath` en `render.yaml`.

## 5. Respaldo y restauración (procedimiento base)

```bash
# Respaldo lógico comprimido (con rol dueño o de solo lectura con acceso completo)
pg_dump --format=custom --no-owner --file="sigcm-$(date -u +%Y%m%dT%H%M%SZ).dump" "$DATABASE_URL"

# Restauración verificada en una base limpia de prueba
createdb db_sigcm_restore_test
pg_restore --no-owner --exit-on-error --dbname="db_sigcm_restore_test" sigcm-*.dump
```

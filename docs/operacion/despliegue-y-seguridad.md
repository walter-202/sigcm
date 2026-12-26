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

## 5. Comprobación y restauración de respaldos

En el equipo de respaldo se necesitan PHP y las dependencias de SIGCM, un cliente PostgreSQL 17 compatible y una carpeta privada de copias finalizadas. Mantener las copias fuera de la raíz pública y del directorio de la aplicación. No montar el repositorio de copias en las réplicas web.

El proceso autorizado de respaldo debe escribir el volcado en formato personalizado de PostgreSQL con extensión temporal .partial y renombrarlo solo después de completarlo. El nombre final sigue el formato `sigcm-AAAAMMDDTHHMMSSZ.dump`, con la hora de inicio en UTC. Registrar junto con ese corte la instantánea del almacenamiento privado `SIGCM_PRIVATE_ROOT`, sus huellas y la versión de la aplicación.

En un proceso de mantenimiento con acceso de solo lectura, ejecutar después de cada copia y desde la supervisión periódica del operador.

~~~bash
php artisan sigcm:backup-check --directory=/mnt/respaldos/sigcm --max-age=24
~~~

El comando toma la fecha del nombre del último archivo finalizado. Cambiar su fecha de modificación no rejuvenece la copia. El límite predeterminado de 24 horas es configurable. El código de salida 1 requiere atención si falta la copia, es antigua, la fecha no es válida, el archivo es un enlace o falla la lectura del catálogo o de los datos. Tras `pg_restore --list`, una segunda pasada con `pg_restore --exit-on-error` descomprime la copia y descarta el SQL en el dispositivo nulo. Los límites son de 30 y 120 segundos respectivamente. Si el archivo crece y se supera el tiempo, comprobar la copia en un entorno aislado antes de considerarla válida. Revisar también que el cliente esté instalado. El resultado se registra como `sigcm.backup-check` sin rutas ni contenido del catálogo. El comando no genera copias, programa tareas ni contacta al servidor PostgreSQL para hacer estas comprobaciones.

La lectura del archivo no acredita que los objetos se puedan restaurar ni que todos los adjuntos estén disponibles. Para validar recuperación, elegir una única copia autorizada, comprobar las huellas del corte y restaurarla en una base desechable vacía y aislada. Usar un servicio de PostgreSQL de ensayo que apunte exclusivamente a esa base, con las credenciales fuera de la línea de comandos.

~~~bash
pg_restore --no-owner --no-privileges --single-transaction --exit-on-error --dbname="service=sigcm_restore_test" "$COPIA_VERIFICADA"
~~~

Restituir el volumen privado del mismo corte en una ubicación de prueba y aplicar los permisos mínimos del rol de aplicación. Comparar las filas, las secuencias, las particiones y las huellas de documentos y comprobantes. Confirmar la lectura con el rol limitado y las relaciones entre factura SIAT, cobro y sede. Registrar tiempos, desfase del corte y anomalías antes de dar por comprobada la restauración. La homologación fiscal, los pagos y los envíos externos deben permanecer desactivados durante el ensayo.

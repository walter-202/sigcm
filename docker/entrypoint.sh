#!/usr/bin/env sh
set -e

PORT="${PORT:-10000}"
SIGCM_ROLE="${SIGCM_ROLE:-web}"

if [ "${1:-}" = "--healthcheck" ]; then
    case "$SIGCM_ROLE" in
        web) exec curl -fsS --max-time 4 "http://127.0.0.1:${PORT}/up" ;;
        worker) ps -o args | grep -Eq '^php artisan queue:work( |$)' ;;
        scheduler) ps -o args | grep -Eq '^php artisan schedule:work( |$)' ;;
        release) exit 0 ;; # La tarea de preparación se evalúa por su código de salida.
        *) exit 1 ;;
    esac
    exit 0
fi

case "$SIGCM_ROLE" in
    web|worker|scheduler|release) ;;
    *) echo "ERROR: SIGCM_ROLE debe ser web, worker, scheduler o release." >&2; exit 1 ;;
esac

# Asegurar estructura y permisos de storage y cache
mkdir -p /var/www/html/storage/framework/sessions \
         /var/www/html/storage/framework/views \
         /var/www/html/storage/framework/cache/data \
         /var/www/html/storage/logs \
         /var/www/html/bootstrap/cache

chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache

# Nunca generar APP_KEY efímero en producción (invalidaría sesiones y secretos cifrados).
case "${APP_KEY}" in
    base64:*)
        ;;
    *)
        if [ -n "${APP_KEY}" ]; then
            export APP_KEY="base64:$(php -r 'echo base64_encode(substr(hash("sha256", getenv("APP_KEY"), true), 0, 32));')"
        elif [ "${APP_ENV:-production}" = "production" ]; then
            echo "ERROR: APP_KEY es obligatorio en producción." >&2
            exit 1
        else
            export APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
        fi
        ;;
esac

if [ "$SIGCM_ROLE" = "worker" ]; then
    timeout=90
    case "${QUEUE_CONNECTION:-database}" in
        database) retry_after=${DB_QUEUE_RETRY_AFTER:-120} ;;
        redis) retry_after=${REDIS_QUEUE_RETRY_AFTER:-120} ;;
        beanstalkd) retry_after=${BEANSTALKD_QUEUE_RETRY_AFTER:-120} ;;
        sqs) retry_after= ;; # La visibilidad se configura en SQS.
        *) echo "ERROR: el worker requiere una cola asíncrona compatible." >&2; exit 1 ;;
    esac
    if [ -n "$retry_after" ] && ! [ "$retry_after" -gt "$timeout" ]; then
        echo "ERROR: retry_after debe superar el timeout de $timeout segundos." >&2
        exit 1
    fi
    echo "==> Iniciando worker de colas de SIGCM..."
    exec php artisan queue:work --sleep=3 --tries=3 --backoff=10 --timeout="$timeout" --max-time=3600
fi

if [ "$SIGCM_ROLE" = "scheduler" ]; then
    echo "==> Iniciando scheduler de SIGCM..."
    exec php artisan schedule:work
fi

# En producción, el orquestador debe ejecutar una sola preparación antes de rotar réplicas.
if [ "$SIGCM_ROLE" = "release" ] || [ "${APP_ENV:-}" = local ] || [ "${APP_ENV:-}" = development ]; then
    echo "==> Ejecutando migraciones y esquemas SQL de SIGCM (PostgreSQL)..."
    php artisan migrate --force --ansi
    php artisan sigcm:preparar-particiones-accesos --no-interaction

    echo "==> Sincronizando roles y permisos (sin cuentas ni datos de demostración)..."
    php artisan db:seed --class=RolesAndPermissionsSeeder --force --ansi

    if [ -n "${ADMIN_EMAIL}" ] && [ -n "${ADMIN_PASSWORD}" ]; then
        echo "==> Verificando la cuenta super_admin inicial (solo se crea si no existe)..."
        php artisan sigcm:create-admin --no-interaction --ansi
    fi

    if [ "$SIGCM_ROLE" = "release" ]; then
        exit 0
    fi
fi

# Reemplazar el puerto dinámico en la configuración de Nginx
sed "s/__PORT__/${PORT}/g" /etc/nginx/http.d/default.conf.template > /etc/nginx/http.d/default.conf

echo "==> Publicando recursos de Filament y optimizando configuración..."
php artisan filament:assets --ansi || true
php artisan storage:link --force --ansi || true
php artisan config:clear --ansi

php artisan config:cache --ansi
php artisan route:cache --ansi
php artisan view:cache --ansi

echo "==> Iniciando PHP-FPM y Nginx en el puerto ${PORT}..."
php-fpm -D
exec nginx -g "daemon off;"

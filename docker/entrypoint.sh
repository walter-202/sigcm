#!/usr/bin/env sh
set -e

PORT="${PORT:-10000}"
SIGCM_ROLE="${SIGCM_ROLE:-web}"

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
        elif [ "${APP_ENV}" = "production" ]; then
            echo "ERROR: APP_KEY es obligatorio en producción." >&2
            exit 1
        else
            export APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
        fi
        ;;
esac

if [ "${SIGCM_ROLE}" = "worker" ]; then
    echo "==> Iniciando worker de colas de SIGCM..."
    exec php artisan queue:work --sleep=3 --tries=3 --timeout=90 --max-time=3600
fi

if [ "${SIGCM_ROLE}" = "scheduler" ]; then
    echo "==> Iniciando scheduler de SIGCM..."
    exec php artisan schedule:work
fi

# Reemplazar el puerto dinámico en la configuración de Nginx
sed "s/__PORT__/${PORT}/g" /etc/nginx/http.d/default.conf.template > /etc/nginx/http.d/default.conf

echo "==> Publicando recursos de Filament y optimizando configuración..."
php artisan filament:assets --ansi || true
php artisan storage:link --force --ansi || true
php artisan config:clear --ansi

echo "==> Ejecutando migraciones y esquemas SQL de SIGCM (PostgreSQL)..."
php artisan migrate --force --ansi

echo "==> Sincronizando roles y permisos (sin cuentas ni datos de demostración)..."
php artisan db:seed --class=RolesAndPermissionsSeeder --force --ansi

if [ -n "${ADMIN_EMAIL}" ] && [ -n "${ADMIN_PASSWORD}" ]; then
    echo "==> Verificando la cuenta super_admin inicial (solo se crea si no existe)..."
    php artisan sigcm:create-admin --no-interaction --ansi
fi

php artisan config:cache --ansi
php artisan route:cache --ansi
php artisan view:cache --ansi

echo "==> Iniciando PHP-FPM y Nginx en el puerto ${PORT}..."
php-fpm -D
exec nginx -g "daemon off;"

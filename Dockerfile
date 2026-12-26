# ==============================================================================
# Stage 1: Frontend build (Vite + Tailwind CSS 4)
# ==============================================================================
FROM node:22-alpine AS frontend

WORKDIR /app

COPY package.json package-lock.json ./
RUN npm ci --ignore-scripts

COPY resources ./resources
COPY public ./public
COPY vite.config.js ./

RUN npm run build

# ==============================================================================
# Stage 2: Runtime PHP 8.3-FPM + Nginx (Alpine)
# ==============================================================================
FROM php:8.3-fpm-alpine

# Instalar dependencias del sistema y extensiones PHP requeridas por Laravel 13,
# Filament 5, PostgreSQL (pdo_pgsql) y filament-excel (zip, gd, intl)
RUN apk add --no-cache \
        nginx \
        curl \
        git \
        unzip \
        icu-dev \
        libpq-dev \
        libzip-dev \
        libpng-dev \
        libjpeg-turbo-dev \
        freetype-dev \
        oniguruma-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) \
        pdo_pgsql \
        pgsql \
        intl \
        zip \
        gd \
        bcmath \
        mbstring \
        opcache \
        pcntl

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Copiar código fuente de la aplicación
COPY . .

# Copiar los assets compilados de Vite desde la etapa frontend
COPY --from=frontend /app/public/build ./public/build

# Instalar dependencias de producción de Composer
RUN composer install \
    --no-dev \
    --no-interaction \
    --prefer-dist \
    --optimize-autoloader

# Un checkout con umask 077 deja los archivos de COPY ilegibles para FPM y Nginx.
# Solo los recursos públicos se comparten con el usuario de Nginx.
RUN chmod 755 /var/www/html \
    && chgrp -R www-data app bootstrap config database lang packages resources routes vendor composer.json \
    && chmod -R g+rX app bootstrap config database lang packages resources routes vendor composer.json \
    && chmod -R a+rX public \
    && su -s /bin/sh www-data -c 'test -r public/index.php && test -r vendor/autoload.php && test -r bootstrap/app.php && test -r composer.json' \
    && su -s /bin/sh nginx -c 'test -r public/index.php && test -r public/build/manifest.json'

# Configurar Nginx y el script de arranque
COPY docker/nginx.conf.template /etc/nginx/http.d/default.conf.template
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN sed -i 's/\r$//' /usr/local/bin/entrypoint.sh \
    && chmod +x /usr/local/bin/entrypoint.sh \
    && chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache

EXPOSE 10000

HEALTHCHECK --interval=30s --timeout=5s --start-period=25s --retries=3 \
    CMD ["/usr/local/bin/entrypoint.sh", "--healthcheck"]

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]

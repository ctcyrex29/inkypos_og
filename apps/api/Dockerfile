# InkyPOS API image for hosts that run Docker (Render's free web services).
# FrankenPHP serves public/ itself, so there is no separate web server to configure.
FROM dunglas/frankenphp:1-php8.4

# pdo_pgsql for the hosted PostgreSQL database (Neon); pdo_mysql is kept for composer's platform check.
RUN install-php-extensions pdo_mysql pdo_pgsql sodium intl opcache zip

# The image grants frankenphp the bind-to-low-ports capability; Render runs containers with
# no-new-privileges, so exec fails with "Operation not permitted". Render's PORT (10000) needs no capability.
RUN apt-get update && apt-get install -y --no-install-recommends libcap2-bin \
    && setcap -r /usr/local/bin/frankenphp \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

# Dependencies first, so code-only changes reuse this layer.
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction

COPY . .
RUN composer dump-autoload --optimize --no-dev \
    && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && php artisan package:discover --ansi \
    && chown -R www-data:www-data storage bootstrap/cache

ENV APP_ENV=production \
    LOG_CHANNEL=stderr

# Render sets PORT (10000 by default). Migrations run on every start, like Railway's pre-deploy step.
CMD ["sh", "-c", "php artisan migrate --force && php artisan inkypos:bootstrap-admin && php artisan config:cache && php artisan route:cache && exec frankenphp php-server --listen :${PORT:-8080} --root public/"]

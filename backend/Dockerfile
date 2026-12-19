# Schoolchoice backend (Laravel 11 / PHP 8.3) production image.
#
# One image, three roles:
#   web       (default CMD) nginx + php-fpm under supervisord, one HTTP port
#   worker    command override: php artisan queue:work ...
#   scheduler command override: php artisan schedule:work
#
# nginx and php-fpm share one container because the target platforms
# (Render web service, plain docker-compose) give a service a single port
# and a single container; splitting nginx into its own image would add a
# second deployable that must stay in lock-step with the PHP code for
# static files. supervisord is PID 1 (root) only to supervise and to fix
# volume permissions in the entrypoint; nginx and php-fpm themselves run
# as the unprivileged www-data user on an unprivileged port ($PORT).

# ---------------------------------------------------------------------------
# Base: php-fpm + extensions + nginx/supervisor runtime
# ---------------------------------------------------------------------------
FROM php:8.3-fpm-alpine AS base

# Runtime libraries kept in the final image. postgresql-client
# (pg_dump/pg_restore), age and gnupg exist for scripts/backup.sh /
# restore.sh (compose backup profile, manual Render-shell backups);
# a pg_dump client newer than the PG16 server is supported.
RUN apk add --no-cache \
        nginx \
        supervisor \
        su-exec \
        gettext \
        libpq \
        libpng \
        libjpeg-turbo \
        libwebp \
        freetype \
        icu-libs \
        libzip \
        oniguruma \
        postgresql-client \
        age \
        gnupg \
    # Build-only dependencies, removed in the same layer.
    && apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS \
        postgresql-dev \
        libpng-dev \
        libjpeg-turbo-dev \
        libwebp-dev \
        freetype-dev \
        icu-dev \
        libzip-dev \
        oniguruma-dev \
        linux-headers \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" \
        pdo_pgsql \
        pgsql \
        gd \
        intl \
        zip \
        bcmath \
        exif \
        pcntl \
        sockets \
        opcache \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apk del .build-deps \
    && rm -rf /tmp/pear

COPY docker/php.ini /usr/local/etc/php/conf.d/zz-schoolchoice.ini
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.conf
COPY docker/php-fpm-www.conf /usr/local/etc/php-fpm.d/zz-schoolchoice.conf
COPY docker/nginx.conf /etc/nginx/nginx.conf
COPY docker/nginx-default.conf.template /etc/nginx/templates/default.conf.template
COPY docker/supervisord.conf /etc/supervisor/supervisord.conf
COPY docker/entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh \
    && mkdir -p /etc/nginx/http.d /var/www/html \
    && rm -f /etc/nginx/http.d/default.conf

WORKDIR /var/www/html

# ---------------------------------------------------------------------------
# Vendor: production Composer dependencies (cached on composer.* changes)
# ---------------------------------------------------------------------------
FROM base AS vendor

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./
RUN composer install \
        --no-dev \
        --no-interaction \
        --no-progress \
        --prefer-dist \
        --no-scripts \
        --no-autoloader

# ---------------------------------------------------------------------------
# Final image
# ---------------------------------------------------------------------------
FROM base AS final

# Production-safe defaults. Every value here can (and secrets must) be
# overridden by the platform/compose environment at runtime.
ARG APP_VERSION=dev
ENV APP_VERSION=${APP_VERSION} \
    APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    LOG_LEVEL=warning \
    PORT=8080 \
    RUN_MIGRATIONS=false \
    PHP_FPM_MAX_CHILDREN=8 \
    PHP_FPM_START_SERVERS=2 \
    PHP_FPM_MIN_SPARE_SERVERS=1 \
    PHP_FPM_MAX_SPARE_SERVERS=3

COPY . .
COPY --from=vendor /var/www/html/vendor ./vendor
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Optimized autoloader + package discovery at build time (no .env needed).
# App code stays root-owned/read-only; only storage and bootstrap/cache
# are writable by the www-data runtime user.
#
# public/storage symlink is created HERE, at build time: public/ is
# root-owned at runtime, so `artisan storage:link` as www-data in the
# entrypoint fails with a permission error and crash-loops the
# container. The symlink target is the volume/disk mount point
# (storage/app), so it stays correct when storage is mounted over it.
RUN composer dump-autoload --no-dev --optimize --no-interaction \
    && php artisan package:discover --ansi \
    && rm /usr/bin/composer \
    && mkdir -p \
        storage/app/public \
        storage/app/private \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
    && rm -rf public/storage \
    && ln -s /var/www/html/storage/app/public public/storage \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R ug+rwX storage bootstrap/cache

EXPOSE 8080

# DB-aware health endpoint (returns 503 when the database is unreachable).
HEALTHCHECK --interval=30s --timeout=5s --start-period=40s --retries=3 \
    CMD wget -q -O /dev/null "http://127.0.0.1:${PORT:-8080}/api/v1/health" || exit 1

ENTRYPOINT ["docker-entrypoint.sh"]
CMD ["supervisord", "-c", "/etc/supervisor/supervisord.conf"]

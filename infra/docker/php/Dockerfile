# Wi-Fi Roam | تجوال واي فاي — Production PHP-FPM Image (Phase 25.1)
# Pinned base image, non-root runtime user, zero embedded secrets.

FROM php:8.2.37-fpm-bookworm AS base

# Refresh OS security fixes within the pinned Debian release before installing extensions.
RUN apt-get update && apt-get upgrade -y --with-new-pkgs \
    && apt-get install -y --no-install-recommends \
    git unzip curl libzip-dev libicu-dev libonig-dev default-mysql-client freeradius-utils chromium fonts-noto-core fonts-dejavu-core clamav clamav-freshclam \
    && rm -f /etc/ssl/private/ssl-cert-snakeoil.key /etc/ssl/certs/ssl-cert-snakeoil.pem \
    && test ! -e /etc/ssl/private/ssl-cert-snakeoil.key \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql bcmath intl mbstring zip opcache \
    && rm -rf /var/lib/apt/lists/*

# Production OPcache & PHP hardening
RUN { \
    echo "opcache.enable=1"; \
    echo "opcache.memory_consumption=128"; \
    echo "opcache.interned_strings_buffer=16"; \
    echo "opcache.max_accelerated_files=10000"; \
    echo "opcache.validate_timestamps=0"; \
    echo "expose_php=Off"; \
    echo "display_errors=Off"; \
    echo "log_errors=On"; \
    echo "upload_max_filesize=5M"; \
    echo "post_max_size=64M"; \
    echo "max_file_uploads=11"; \
    } > /usr/local/etc/php/conf.d/wifi-roam-prod.ini

WORKDIR /var/www/html

FROM base AS vendor
COPY --from=composer:2.8.5 /usr/bin/composer /usr/bin/composer
COPY backend/composer.json backend/composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-autoloader

FROM base AS production
COPY --from=vendor /var/www/html/vendor ./vendor
COPY --chown=www-data:www-data backend/ ./
COPY --from=composer:2.8.5 /usr/bin/composer /usr/bin/composer
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative \
    && rm -f /usr/bin/composer \
    && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R 0775 storage bootstrap/cache

USER www-data

HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
    CMD php -r "\$s = @fsockopen('127.0.0.1', 9000, \$e, \$m, 2); if (! \$s) { exit(1); } fclose(\$s); exit(is_writable('/var/www/html/storage/logs') ? 0 : 1);"

CMD ["php-fpm"]

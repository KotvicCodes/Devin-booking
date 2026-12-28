# One image for the web server, the queue worker and the scheduler. Nothing in it runs as root.

FROM php:8.4-fpm-alpine AS base

RUN apk add --no-cache icu-libs libzip libpng libjpeg-turbo freetype \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev libzip-dev libpng-dev libjpeg-turbo-dev freetype-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" gd intl opcache pcntl pdo_mysql zip \
    && apk del .build-deps

WORKDIR /var/www/html


FROM base AS vendor

RUN apk add --no-cache git unzip
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader

COPY . .
RUN mkdir -p bootstrap/cache storage/app/public storage/logs \
        storage/framework/cache/data storage/framework/sessions storage/framework/views \
    && composer dump-autoload --no-dev --optimize --no-interaction


# The admin theme is built from the stylesheets that Filament and the calendar ship in vendor/.
FROM node:24-alpine AS frontend

WORKDIR /var/www/html
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY --from=vendor /var/www/html ./
RUN npm run build


FROM base AS app

RUN apk add --no-cache nginx supervisor \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY deploy/php.ini "$PHP_INI_DIR/conf.d/zz-app.ini"
COPY deploy/php-fpm.conf /usr/local/etc/php-fpm.d/zzz-app.conf
COPY deploy/nginx.conf /etc/nginx/nginx.conf
COPY deploy/supervisord.conf /etc/supervisord.conf
COPY --chmod=755 docker-entrypoint.sh /docker-entrypoint.sh

COPY --from=vendor /var/www/html ./
COPY --from=frontend /var/www/html/public/build ./public/build
# The code stays read-only for the app; only these two directories are writable.
RUN chown -R www-data:www-data storage bootstrap/cache

# Compiled templates belong to the image version, so keep them out of the persistent storage volume.
ENV VIEW_COMPILED_PATH=/tmp/views

USER www-data
EXPOSE 8080
ENTRYPOINT ["/docker-entrypoint.sh"]
CMD ["web"]

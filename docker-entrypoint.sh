#!/bin/sh
# web (default)     -> prepare the database, then nginx + php-fpm
# any other command -> run it, e.g. `php artisan queue:work`
set -e

mkdir -p "$VIEW_COMPILED_PATH" storage/app/public storage/logs \
    storage/framework/cache/data storage/framework/sessions storage/framework/views

if [ "$1" = "web" ]; then
    # Only the web container migrates. The others wait until it is healthy.
    php artisan migrate --force
fi

# Cached configuration would hide changes made during development.
if [ "$APP_ENV" = "production" ]; then
    php artisan optimize
fi

if [ "$1" = "web" ]; then
    exec supervisord -c /etc/supervisord.conf
fi

exec "$@"

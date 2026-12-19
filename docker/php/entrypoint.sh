#!/bin/sh
set -eu
if [ "${1:-}" = "php-fpm" ] && [ "${APP_ENV:-}" = "production" ]; then
    php artisan config:cache
    php artisan route:cache
    php artisan event:cache
fi
exec "$@"

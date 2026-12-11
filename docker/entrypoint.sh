#!/usr/bin/env bash
set -euo pipefail

cd /var/www/html

mkdir -p storage/framework/{cache/data,sessions,views} storage/logs storage/app/public bootstrap/cache database
chown -R www-data:www-data storage bootstrap/cache database 2>/dev/null || true
chmod -R ug+rwx storage bootstrap/cache database 2>/dev/null || true

php artisan signaculum:check --no-interaction

if [[ -z "${APP_KEY:-}" ]]; then
  php artisan key:generate --force --ansi
fi

if [[ ! -f storage/oauth-private.key || ! -f storage/oauth-public.key ]]; then
  php artisan passport:keys --force --ansi
fi

if [[ "${RUN_MIGRATIONS:-false}" == "true" ]]; then
  php artisan migrate --force --no-interaction
  # Roles/permissions are not seeded by migrate; sync before the app serves traffic.
  php artisan signaculum:sync-permissions --no-interaction
  # F2: webhook config, columns and schedule; a broken setup stops the container here.
  php artisan outbound:check --no-interaction
fi

php-fpm -D
exec nginx -g 'daemon off;'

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

if [[ ! -f storage/oauth-private.key ]]; then
  php artisan passport:keys --force --ansi
elif [[ ! -f storage/oauth-public.key && -z "${PASSPORT_PUBLIC_KEY:-}" ]]; then
  # Never rotate a present private key: derive the lost public half from it.
  php -r '$k = openssl_pkey_get_private(file_get_contents("storage/oauth-private.key")); if ($k === false || ! file_put_contents("storage/oauth-public.key", openssl_pkey_get_details($k)["key"])) { fwrite(STDERR, "Cannot derive storage/oauth-public.key from storage/oauth-private.key.\n"); exit(1); }'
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

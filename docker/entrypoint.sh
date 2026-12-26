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
  php -r '$k = openssl_pkey_get_private(file_get_contents("storage/oauth-private.key")); if ($k === false || ! file_put_contents("storage/oauth-public.key", openssl_pkey_get_details($k)["key"])) { fwrite(STDERR, "Cannot derive storage/oauth-public.key from storage/oauth-private.key.\n"); exit(1); } chmod("storage/oauth-public.key", 0660);'
fi

# Keys created above belong to root; php-fpm (www-data) must read them (mode 0600 / 0660, as passport:keys sets).
chown www-data:www-data storage/oauth-private.key storage/oauth-public.key 2>/dev/null || true

if [[ "${RUN_MIGRATIONS:-false}" == "true" ]]; then
  # Read the one-shot encryption setting from the environment, even with a cache from an earlier boot.
  php artisan config:clear --no-interaction
  php artisan migrate --force --no-interaction
  # Roles/permissions are not seeded by migrate; sync before the app serves traffic.
  php artisan signaculum:sync-permissions --no-interaction
  OUTBOUND_ACCEPT_LEGACY_ENCRYPTION=true php artisan outbound:reencrypt --no-interaction
  # F2: webhook config, columns and schedule; a broken setup stops the container here.
  php artisan outbound:check --no-interaction
fi

php-fpm -D
exec nginx -g 'daemon off;'

#!/bin/sh
set -eu

cd /var/www/html

if [ ! -f .env ]; then
    echo "Missing .env" >&2
    exit 1
fi

# queue / scheduler share the image but must not run migrations or touch the public volume.
if [ "${CONTAINER_ROLE:-app}" != "app" ]; then
    php artisan config:cache
    exec docker-php-entrypoint "$@"
fi

if ! grep -q '^APP_KEY=base64:' .env; then
    php artisan key:generate --force
fi

mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs storage/app/public database
if [ ! -f database/database.sqlite ]; then
    touch database/database.sqlite
fi
chown -R www-data:www-data storage bootstrap/cache database

# Volume st-clinik-public is the source of truth for Vite assets after first deploy.
# Fill files missing from the volume (index.php on a fresh server, where deploy-production.sh
# syncs build/ before the first boot) without overwriting the deployed build, then keep
# the container in sync with the volume.
if [ -d /var/www/html/public-export ]; then
    cp -an /var/www/html/public/. /var/www/html/public-export/
    cp -a /var/www/html/public-export/. /var/www/html/public/
fi

php artisan package:discover --ansi >/dev/null 2>&1 || true
php artisan migrate --force
if [ "${SEED_ON_BOOT:-false}" = "true" ]; then
    if [ ! -f storage/app/.seeded ]; then
        php artisan db:seed --force
        touch storage/app/.seeded
    fi
fi

php artisan storage:link --force >/dev/null 2>&1 || true
# nginx serves from the shared public volume; expose uploaded files via a relative symlink.
if [ -d /var/www/html/public-export ]; then
    rm -f /var/www/html/public-export/storage
    ln -sfn ../storage/app/public /var/www/html/public-export/storage
fi
php artisan config:cache
php artisan route:clear
php artisan view:cache

exec docker-php-entrypoint "$@"

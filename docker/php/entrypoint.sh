#!/bin/sh
set -e

if [ "$1" = "php-fpm" ]; then
    mkdir -p var/cache var/log var/backups var/uploads/attachments public/uploads/pacientes/files public/media/cache

    if [ "${APP_ENV:-prod}" = "dev" ] && [ ! -f vendor/autoload.php ]; then
        composer install --no-interaction --prefer-dist
    fi

    php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
    chown -R www-data:www-data var public/uploads public/media
fi

exec "$@"

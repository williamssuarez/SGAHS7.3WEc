# syntax=docker/dockerfile:1

FROM php:8.2-fpm-alpine AS php_base

WORKDIR /var/www/html

RUN apk add --no-cache \
        icu-libs \
        libzip \
        libpng \
        libjpeg-turbo \
        freetype \
        libwebp \
        libpq \
        postgresql16-client \
    && apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS \
        icu-dev \
        libzip-dev \
        libpng-dev \
        libjpeg-turbo-dev \
        freetype-dev \
        libwebp-dev \
        postgresql-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" \
        pdo \
        pdo_pgsql \
        pgsql \
        intl \
        gd \
        zip \
        opcache \
    && apk del .build-deps

FROM php_base AS composer_deps

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    APP_ENV=prod \
    APP_DEBUG=0

COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --prefer-dist --no-interaction --no-progress

COPY .env ./
COPY bin ./bin
COPY config ./config
COPY public ./public
COPY src ./src
COPY templates ./templates
COPY translations ./translations

RUN composer dump-autoload --no-dev --classmap-authoritative \
    && php bin/console assets:install public --no-interaction

FROM node:20-alpine AS assets_build

WORKDIR /app

COPY package.json package-lock.json webpack.config.js ./
COPY --from=composer_deps /var/www/html/vendor/symfony/ux-turbo/assets ./vendor/symfony/ux-turbo/assets
COPY --from=composer_deps /var/www/html/public/bundles ./public/bundles

RUN npm ci --no-audit --no-fund

COPY assets ./assets
RUN npm run build

FROM php_base AS php_prod

ENV APP_ENV=prod \
    APP_DEBUG=0

COPY docker/php/prod.ini /usr/local/etc/php/conf.d/99-sgahs-prod.ini

COPY --from=composer_deps /var/www/html ./
COPY --from=assets_build /app/public/build ./public/build
COPY migrations ./migrations

COPY docker/php/entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN sed -i 's/\r$//' /usr/local/bin/docker-entrypoint.sh \
    && chmod +x /usr/local/bin/docker-entrypoint.sh \
    && mkdir -p var/cache var/log var/backups var/uploads/attachments public/uploads/pacientes/files public/media/cache \
    && php bin/console cache:warmup --env=prod --no-debug \
    && chown -R www-data:www-data var public/uploads public/media

ENTRYPOINT ["/usr/local/bin/docker-entrypoint.sh"]
CMD ["php-fpm"]

FROM php_base AS php_dev

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/php/dev.ini /usr/local/etc/php/conf.d/99-sgahs-dev.ini
COPY docker/php/entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN sed -i 's/\r$//' /usr/local/bin/docker-entrypoint.sh \
    && chmod +x /usr/local/bin/docker-entrypoint.sh

ENTRYPOINT ["/usr/local/bin/docker-entrypoint.sh"]
CMD ["php-fpm"]

FROM nginx:1.27-alpine AS nginx_prod

COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --from=php_prod /var/www/html/public /var/www/html/public

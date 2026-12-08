# Isolated build for st-clinik preview. Does not share images with other projects.
FROM node:22-bookworm-slim AS assets
WORKDIR /app
COPY package.json package-lock.json* ./
RUN npm ci --ignore-scripts
COPY resources ./resources
COPY vite.config.ts tsconfig.json ./
COPY public ./public
RUN npm run build

# Inertia SSR: отдельный лёгкий Node-контейнер. Бандл bootstrap/ssr/app.js сам поднимает HTTP-сервер на :13714,
# а react / @inertiajs/react подтягивает из node_modules (только prod-зависимости).
FROM node:22-bookworm-slim AS ssr
ENV NODE_ENV=production
WORKDIR /app
COPY package.json package-lock.json* ./
RUN npm ci --omit=dev --ignore-scripts
COPY --from=assets /app/bootstrap/ssr ./bootstrap/ssr
EXPOSE 13714
CMD ["node", "bootstrap/ssr/app.js"]

FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-progress --no-scripts

FROM php:8.3-fpm-bookworm
ARG DEBIAN_MIRROR=mirror.yandex.ru
RUN sed -i "s|deb.debian.org|${DEBIAN_MIRROR}|g" /etc/apt/sources.list.d/debian.sources \
    && apt-get update && apt-get install -y --no-install-recommends \
        git unzip curl ca-certificates libzip-dev libicu-dev libsqlite3-0 libsqlite3-dev sqlite3 libpq-dev \
        libpng-dev libjpeg62-turbo-dev libwebp-dev libfreetype6-dev \
    && install -d /usr/share/postgresql-common/pgdg \
    && curl -fsSL --retry 3 -o /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc "https://${DEBIAN_MIRROR}/mirrors/postgresql/ACCC4CF8.asc" \
    && echo "deb [signed-by=/usr/share/postgresql-common/pgdg/apt.postgresql.org.asc] https://${DEBIAN_MIRROR}/mirrors/postgresql bookworm-pgdg main" > /etc/apt/sources.list.d/pgdg.list \
    && apt-get update && apt-get install -y --no-install-recommends postgresql-client-17 \
    && docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
    && docker-php-ext-install -j$(nproc) intl zip pcntl opcache pdo_sqlite pdo_pgsql gd \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

# Корень НУЦ Минцифры: securepay.tinkoff.ru и часть российских API отдают цепочку Russian Trusted Root CA,
# которой нет в наборе Mozilla/Debian. Промежуточный сертификат присылает сервер, в доверенные кладём только корень.
COPY deploy/certs/russian_trusted_root_ca.crt /usr/local/share/ca-certificates/russian_trusted_root_ca.crt
RUN update-ca-certificates

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
COPY . .
COPY --from=vendor /app/vendor ./vendor
COPY --from=assets /app/public/build ./public/build
COPY --from=assets /app/bootstrap/ssr ./bootstrap/ssr
RUN composer dump-autoload -o --no-dev --no-interaction

RUN mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs storage/app/public database \
    && chown -R www-data:www-data storage bootstrap/cache database \
    && chmod -R ug+rwx storage bootstrap/cache

COPY deploy/php.ini /usr/local/etc/php/conf.d/st-clinik.ini
COPY deploy/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

EXPOSE 9000
ENTRYPOINT ["/entrypoint.sh"]
CMD ["php-fpm"]

# Pinned once: "vendor" builds from this stage and "dev" copies the binary from it.
FROM composer:2.11.4@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e AS composer

FROM dunglas/frankenphp:1.14.3-php8.5.14-alpine@sha256:8b15993933947cce4fa9dc1f071f4c97cb58642d5ec7dd72ff8145330ca41dc6 AS base

# Unpinned upgrade on purpose: it picks up the Alpine security fixes published since the base image
# was built.
# hadolint ignore=DL3017
RUN apk upgrade --no-cache \
    && install-php-extensions pdo_pgsql opcache \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php/app.ini "$PHP_INI_DIR/conf.d/zz-app.ini"
COPY docker/frankenphp/Caddyfile /etc/frankenphp/Caddyfile

WORKDIR /app

ENV APP_ENV=prod

# The only healthcheck definition, inherited by "dev" and "prod" and used by Compose.
# It calls the Caddy admin endpoint, only reachable from inside the container.
# It only proves that the web server is up: it will be pointed at a real health endpoint when the
# application lands.
HEALTHCHECK --interval=5s --timeout=3s --retries=10 \
    CMD ["curl", "-fsS", "-o", "/dev/null", "http://localhost:2019/metrics"]

FROM composer AS vendor

WORKDIR /app

# Dependencies first, so that this layer is cached until they change.
# Platform requirements are ignored: this image only downloads, the "base" stage runs the code.
COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-progress --no-interaction --ignore-platform-reqs

COPY . .
# The application is root-owned in the final image: it must be readable by others, whatever the
# permissions of the checkout.
RUN composer dump-autoload --no-dev --classmap-authoritative \
    && chmod -R u=rwX,go=rX /app

FROM base AS dev

COPY --from=composer /usr/bin/composer /usr/local/bin/composer

# git follows the Alpine repository of the pinned base image.
# hadolint ignore=DL3018
RUN apk add --no-cache git \
    && git config --system --add safe.directory /app

COPY docker/php/dev.ini "$PHP_INI_DIR/conf.d/zzz-dev.ini"

ENV APP_ENV=dev \
    COMPOSER_HOME=/tmp/composer

FROM base AS prod

# https://frankenphp.dev/docs/docker/#running-with-no-capabilities
# Port 8080 is not privileged, so the file capability of the binary is removed: a binary carrying one
# cannot be executed when all capabilities are dropped and "no-new-privileges" is set.
RUN addgroup -g 10001 app \
    && adduser -D -u 10001 -G app app \
    && setcap -r /usr/local/bin/frankenphp \
    && chown -R app:app /config/caddy /data/caddy

# Code, dependencies and the warmed cache stay root-owned, so that the application cannot change them.
COPY --from=vendor /app /app

# The two variables exist for this command only and are not kept in the image environment.
# var/share holds the runtime data (cache.app pool): it is the only writable directory of the application.
RUN APP_SECRET=build-only DATABASE_URL="postgresql://build:build@localhost:5432/build?serverVersion=18" \
    php bin/console cache:warmup \
    && mkdir -p var/share \
    && chown -R app:app var/share

USER 10001:10001

EXPOSE 8080

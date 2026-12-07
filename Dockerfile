# syntax=docker/dockerfile:1

ARG PHP_VERSION=8.5

############################################
# Base: FrankenPHP (Caddy) as an unprivileged user on :8080
############################################
FROM serversideup/php:${PHP_VERSION}-frankenphp AS base

# TRUSTED_PROXY=off: client addresses come from the TCP peer, never X-Forwarded-For. The image default trusts
# Cloudflare plus every private range, so any container beside it could spoof its address. Behind a real proxy,
# set it to that proxy (see /etc/frankenphp/trusted-proxy/).
ENV APP_BASE_DIR=/var/www/html \
    CADDY_SERVER_ROOT=/var/www/html/example/public \
    HEALTHCHECK_PATH=/up \
    PHP_OPCACHE_ENABLE=1 \
    TRUSTED_PROXY=off

WORKDIR /var/www/html

############################################
# Development: bind-mount the repository, no worker, no opcache
############################################
FROM base AS development

ARG USER_ID=1000
ARG GROUP_ID=1000

USER root
COPY --chmod=755 docker/entrypoint.d/ /etc/entrypoint.d/
RUN docker-php-serversideup-set-id www-data ${USER_ID}:${GROUP_ID} \
# SPX profiler (dev only; ZTS support is beta upstream). Build with --build-arg WITH_SPX=false to skip.
ARG WITH_SPX=true
    && docker-php-serversideup-set-file-permissions --owner ${USER_ID}:${GROUP_ID} --service frankenphp
USER www-data

RUN if [ "${WITH_SPX}" = "true" ]; then install-php-extensions spx; fi
COPY docker/php/spx.ini /usr/local/etc/php/conf.d/zz-spx.ini
ENV APP_DEBUG=true \
    PHP_OPCACHE_ENABLE=0 \
    PHP_DISPLAY_ERRORS=On \
    PHP_ERROR_REPORTING=32767

############################################
# Production: immutable image, FrankenPHP worker mode
############################################
FROM base AS production

# The worker is wired here, not detected by the app: Caddy sends every request to example/worker.php.
ENV APP_DEBUG=false \
    CADDY_PHP_SERVER_OPTIONS="import /etc/frankenphp/plumber/worker.caddyfile"

COPY --chown=www-data:www-data docker/caddy/worker.caddyfile /etc/frankenphp/plumber/worker.caddyfile

# Dependency layer first: it only rebuilds when the manifests change.
COPY --chown=www-data:www-data composer.json ./
COPY --chown=www-data:www-data src ./src
COPY --chown=www-data:www-data example/composer.json example/composer.lock ./example/
RUN --mount=type=cache,target=/tmp/composer-cache,uid=33,gid=33 \
    COMPOSER_CACHE_DIR=/tmp/composer-cache composer install \
        --working-dir=example \
        --no-dev --no-interaction --no-progress --no-scripts --no-autoloader --prefer-dist

COPY --chown=www-data:www-data example ./example
RUN composer dump-autoload --working-dir=example --no-dev --classmap-authoritative --no-interaction

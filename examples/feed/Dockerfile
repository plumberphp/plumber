# syntax=docker/dockerfile:1
# Build context: the repository root (compose.yaml sets it), so the image gets packages/, where the example's
# composer.json path repository finds them. From the root: docker build -f examples/feed/Dockerfile .

# FrankenPHP (Caddy) as the unprivileged www-data user on :8080, SQLite on the /storage volume.
FROM serversideup/php:8.5-frankenphp@sha256:2e57bf28fa5758cabbab62241f3209dec3763c9d89d7b7cebc6ef23bf6f1d625

# Every request that is not a file in public/ goes to worker.php (worker mode).
# TRUSTED_PROXY=off: client addresses come from the TCP peer, never from a header anyone can send.
ENV APP_DEBUG=false \
    CADDY_SERVER_ROOT=/var/www/html/public \
    CADDY_PHP_SERVER_OPTIONS="import /etc/frankenphp/app/worker.caddyfile" \
    DB_PATH=/storage/app.sqlite \
    FEED_SHOP_URL=https://shop.example \
    HEALTHCHECK_PATH=/up \
    PHP_OPCACHE_ENABLE=1 \
    TRUSTED_PROXY=off

WORKDIR /var/www/html

# Code and dependencies are root-owned: the app can read them, not rewrite them.
USER root
COPY examples/feed/docker/caddy/worker.caddyfile /etc/frankenphp/app/worker.caddyfile
COPY --chmod=755 examples/feed/docker/entrypoint.d/ /etc/entrypoint.d/

# Dependencies first: this layer only rebuilds when the packages, composer.json or composer.lock change. The path
# repository is ../../packages from the app, so /var/packages.
COPY packages /var/packages
COPY examples/feed/composer.json examples/feed/composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-autoloader

COPY examples/feed .
# Composer leaves the image. The FrankenPHP binary loses its file capability (binding ports below 1024, unused on
# :8080): a copy drops it, so the container also starts with no capabilities and no-new-privileges.
# /storage keeps the SQLite file, public/files the feed bin/build-feed.php writes (both volumes).
RUN composer dump-autoload --no-dev --classmap-authoritative --no-interaction \
    && rm -f "$(command -v composer)" \
    && bin="$(command -v frankenphp)" && cp "$bin" /tmp/frankenphp && mv /tmp/frankenphp "$bin" \
    && mkdir /storage public/files && chown www-data:www-data /storage public/files
USER www-data

# syntax=docker/dockerfile:1

# FrankenPHP (Caddy) as the unprivileged www-data user on :8080, the port fly.toml's internal_port names.
# docker/start.sh starts as root to hand the volume to www-data, then drops root before any PHP runs.
FROM serversideup/php:8.5-frankenphp@sha256:2e57bf28fa5758cabbab62241f3209dec3763c9d89d7b7cebc6ef23bf6f1d625

# Every request that is not a file in public/ goes to worker.php (worker mode).
# TRUSTED_PROXY=off: client addresses come from the TCP peer, never from a header anyone can send.
# A body is at most PHP_POST_MAX_SIZE (Caddy refuses a larger one unread, docker/caddy/request-body.caddyfile), an
# uploaded file at most PHP_UPLOAD_MAX_FILE_SIZE: raise both together, here or with fly.toml's [env].
ENV APP_DEBUG=false \
    CADDY_SERVER_ROOT=/var/www/html/public \
    CADDY_PHP_SERVER_OPTIONS="import /etc/frankenphp/app/worker.caddyfile" \
    DB_PATH=/storage/app.sqlite \
    HEALTHCHECK_PATH=/up \
    PHP_OPCACHE_ENABLE=1 \
    PHP_POST_MAX_SIZE=1M \
    PHP_UPLOAD_MAX_FILE_SIZE=1M \
    TRUSTED_PROXY=off

WORKDIR /var/www/html

# Code and dependencies are root-owned: the app can read them, not rewrite them.
USER root
COPY docker/caddy/worker.caddyfile /etc/frankenphp/app/worker.caddyfile
COPY docker/caddy/request-body.caddyfile /etc/frankenphp/caddyfile-server.d/request-body.caddyfile
COPY --chmod=755 docker/entrypoint.d/ /etc/entrypoint.d/
COPY --chmod=755 docker/start.sh /usr/local/bin/start

# Dependencies first: this layer only rebuilds when composer.json or composer.lock change. A project made with
# `composer create-project` has a lock; commit it.
COPY composer.json composer.lock* ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-autoloader

COPY . .
# Composer leaves the image. The FrankenPHP binary loses its file capability (binding ports below 1024, unused on
# :8080): a copy drops it, so it still starts with no-new-privileges and every capability dropped but the three
# start needs (CHOWN, SETUID, SETGID, see compose.yaml).
# /storage is where the volume (Fly) or the named volume (Compose) keeps the database.
RUN composer dump-autoload --no-dev --classmap-authoritative --no-interaction \
    && rm -f "$(command -v composer)" \
    && bin="$(command -v frankenphp)" && cp "$bin" /tmp/frankenphp && mv /tmp/frankenphp "$bin" \
    && mkdir /storage && chown www-data:www-data /storage

# Still root here: start drops to www-data itself, after fixing the volume's owner. A Docker volume copies this
# /storage's owner; a Fly volume doesn't.
ENTRYPOINT ["start"]
# PHP reads a body before the app runs, so a slow upload holds a worker thread until its last byte arrives. FrankenPHP
# then starts more threads, up to max_threads, instead of queueing every other request behind the slow ones: about
# 2 MB each, plus the body it holds. max_threads is 64, or 2 per CPU plus one with 32 CPUs or more: FrankenPHP starts
# 2 worker threads per CPU and won't start unless max_threads is above that. Setting FRANKENPHP_CONFIG replaces it.
CMD ["sh", "-c", "t=$((2 * ${GOMAXPROCS:-$(nproc)} + 1)) \
    && export FRANKENPHP_CONFIG=\"${FRANKENPHP_CONFIG:-max_threads $((t > 64 ? t : 64))}\" \
    && exec frankenphp run --config /etc/frankenphp/Caddyfile --adapter caddyfile"]

# syntax=docker/dockerfile:1
# Build context: the repository root (compose.yaml sets it), so the image gets packages/ next to examples/app/, where
# the app's composer.json path repository finds them. From the root: docker build -f examples/app/Dockerfile .

############################################
# Base: FrankenPHP (Caddy) as an unprivileged user on :8080
############################################
FROM serversideup/php:8.5-frankenphp@sha256:2e57bf28fa5758cabbab62241f3209dec3763c9d89d7b7cebc6ef23bf6f1d625 AS base

# TRUSTED_PROXY=off: client addresses come from the TCP peer, never X-Forwarded-For. The image default trusts
# Cloudflare plus every private range, so any container beside it could spoof its address. Behind a real proxy,
# set it to that proxy (see /etc/frankenphp/trusted-proxy/).
ENV APP_BASE_DIR=/var/www/html \
    CADDY_SERVER_ROOT=/var/www/html/examples/app/public \
    HEALTHCHECK_PATH=/up \
    PHP_OPCACHE_ENABLE=1 \
    TRUSTED_PROXY=off

WORKDIR /var/www/html

# php-amqplib (plumberphp/rabbitmq) needs the sockets extension.
USER root
RUN install-php-extensions sockets
USER www-data

############################################
# Development: bind-mount the repository, no worker, no opcache
############################################
FROM base AS development

ARG USER_ID=1000
ARG GROUP_ID=1000
# SPX profiler (dev only; ZTS support is beta upstream). Build with --build-arg WITH_SPX=false to skip.
ARG WITH_SPX=true

USER root
COPY --chmod=755 examples/app/docker/entrypoint.d/ /etc/entrypoint.d/
RUN if [ "${WITH_SPX}" = "true" ]; then install-php-extensions spx; fi
COPY examples/app/docker/php/spx.ini /usr/local/etc/php/conf.d/zz-spx.ini
RUN docker-php-serversideup-set-id www-data ${USER_ID}:${GROUP_ID} \
    && docker-php-serversideup-set-file-permissions --owner ${USER_ID}:${GROUP_ID} --service frankenphp
USER www-data

ENV APP_DEBUG=true \
    PHP_OPCACHE_ENABLE=0 \
    PHP_DISPLAY_ERRORS=On \
    PHP_ERROR_REPORTING=32767

############################################
# Production: immutable image, FrankenPHP worker mode
############################################
FROM base AS production

# The worker is wired here, not detected by the app: Caddy sends every request to examples/app/worker.php.
ENV APP_DEBUG=false \
    CADDY_PHP_SERVER_OPTIONS="import /etc/frankenphp/plumber/worker.caddyfile"

# A body is at most PHP_POST_MAX_SIZE (Caddy refuses a larger one unread, docker/caddy/request-body.caddyfile), an
# uploaded file at most PHP_UPLOAD_MAX_FILE_SIZE: 3M, so POST /images gets its 2 MiB. Raise both together, here or
# with compose.production.yaml's environment.
ENV PHP_POST_MAX_SIZE=3M \
    PHP_UPLOAD_MAX_FILE_SIZE=3M

# Code and dependencies are root-owned: the runtime user (www-data) can read them but not rewrite them.
USER root
COPY examples/app/docker/caddy/worker.caddyfile /etc/frankenphp/plumber/worker.caddyfile
COPY examples/app/docker/caddy/request-body.caddyfile /etc/frankenphp/caddyfile-server.d/request-body.caddyfile

# Dependency layer first: it only rebuilds when the manifests change.
COPY packages ./packages
COPY examples/app/composer.json examples/app/composer.lock ./examples/app/
RUN --mount=type=cache,target=/tmp/composer-cache \
    COMPOSER_CACHE_DIR=/tmp/composer-cache composer install \
        --working-dir=examples/app \
        --no-dev --no-interaction --no-progress --no-scripts --no-autoloader --prefer-dist

COPY examples/app ./examples/app
# Composer has no use at runtime, so it leaves the image. The FrankenPHP binary loses its file capability (binding
# ports below 1024, unused on :8080): a copy drops it, so the container runs with no capabilities and no-new-privileges.
RUN composer dump-autoload --working-dir=examples/app --no-dev --classmap-authoritative --no-interaction \
    && rm -f "$(command -v composer)" \
    && bin="$(command -v frankenphp)" && cp "$bin" /tmp/frankenphp && mv /tmp/frankenphp "$bin"
# UPLOAD_DIR in compose.production.yaml: a new volume takes this directory's owner, so www-data can write to it.
RUN install -d -o www-data -g www-data /var/www/uploads
USER www-data
# PHP reads a body before the app runs, so a slow upload holds a worker thread until its last byte arrives. FrankenPHP
# then starts more threads, up to max_threads, instead of queueing every other request behind the slow ones: about
# 2 MB each, plus the body it holds. max_threads is 64, or 2 per CPU plus one with 32 CPUs or more: FrankenPHP starts
# 2 worker threads per CPU and won't start unless max_threads is above that. Setting FRANKENPHP_CONFIG replaces it.
CMD ["sh", "-c", "t=$((2 * ${GOMAXPROCS:-$(nproc)} + 1)) \
    && export FRANKENPHP_CONFIG=\"${FRANKENPHP_CONFIG:-max_threads $((t > 64 ? t : 64))}\" \
    && exec frankenphp run --config /etc/frankenphp/Caddyfile --adapter caddyfile"]

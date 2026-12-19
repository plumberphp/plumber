#!/usr/bin/env sh
# The image's entrypoint. It starts as root only to make the database volume writable: Fly mounts a new volume at
# /storage owned by root (uid 0, mode 0755), and the app runs as www-data. Then it drops root for good, before any
# PHP runs, and hands over to serversideup's entrypoint (entrypoint.d, then FrankenPHP).
set -e
if [ "$(id -u)" = 0 ]; then
    [ "$(stat -c %u /storage)" = "$(id -u www-data)" ] || chown www-data:www-data /storage
    exec setpriv --reuid=www-data --regid=www-data --init-groups -- docker-php-serversideup-entrypoint "$@"
fi
exec docker-php-serversideup-entrypoint "$@"

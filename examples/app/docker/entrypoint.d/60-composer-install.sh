#!/usr/bin/env sh
# Development only: install the example's dependencies on first start of a fresh bind mount.
# serversideup sources entrypoint.d scripts with sh (". script"), so this stays POSIX sh whatever the shebang says.
set -e
if [ ! -f "$APP_BASE_DIR/examples/app/vendor/autoload.php" ]; then
    echo "composer install (examples/app)"
    composer install --working-dir="$APP_BASE_DIR/examples/app" --no-interaction --no-progress
fi

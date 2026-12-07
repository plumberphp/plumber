#!/bin/sh
# Development only: install the example's dependencies on first start of a fresh bind mount.
set -e
if [ ! -f "$APP_BASE_DIR/example/vendor/autoload.php" ]; then
    echo "composer install (example)"
    composer install --working-dir="$APP_BASE_DIR/example" --no-interaction --no-progress
fi

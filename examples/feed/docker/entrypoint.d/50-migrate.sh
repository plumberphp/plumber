#!/usr/bin/env sh
# serversideup sources entrypoint.d scripts with sh before FrankenPHP starts: the schema is in place, and an empty
# table seeded (SEED_ROWS), before the first request.
set -e
php "$APP_BASE_DIR/bin/migrate.php"
php "$APP_BASE_DIR/bin/seed.php"

#!/usr/bin/env sh
# serversideup sources entrypoint.d scripts with sh before FrankenPHP starts: the schema is in place before the
# first request, on every start.
set -e
php "$APP_BASE_DIR/bin/migrate.php"

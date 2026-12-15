#!/usr/bin/env sh
# Runs the example's tests against MySQL, MariaDB and PostgreSQL from compose.yaml (profile `servers`), then removes
# them. SQLite needs no server: `composer test` runs those cases on its own. KEEP=1 leaves the servers running.
set -eu

here="$(cd "$(dirname "$0")/.." && pwd)"
root="$(cd "$here/../.." && pwd)"

# compose.yaml requires the app's settings even for the servers alone; these never reach an app.
export API_KEY=unused ENCRYPTION_KEYS=unused BLIND_INDEX_KEY=unused
compose() { docker compose -f "$here/compose.yaml" --profile servers "$@"; }

compose up -d --wait
if [ "${KEEP:-0}" != 1 ]; then
    trap 'compose down -v' EXIT
fi

cd "$root"
PLUMBER_ENCRYPTION_SERVERS=1 vendor/bin/pest --test-directory=packages examples/encryption/tests "$@"

#!/usr/bin/env sh
# Runs the TLS tests against throwaway TLS-only MariaDB and PostgreSQL containers, then removes them.
# KEEP=1 leaves the containers running (for a re-run, or psql/mariadb by hand). See README.md.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
root="$(cd "$here/../../../.." && pwd)"

[ -f "$here/certs/ca.crt" ] || "$here/certs.sh"

docker compose -f "$here/compose.yaml" up -d --wait
if [ "${KEEP:-0}" != 1 ]; then
    trap 'docker compose -f "$here/compose.yaml" down' EXIT
fi

cd "$root"
PLUMBER_DATABASE_TLS=1 vendor/bin/pest --test-directory=packages packages/database/tests/Tls/TlsTest.php "$@"

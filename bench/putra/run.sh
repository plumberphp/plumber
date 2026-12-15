#!/usr/bin/env bash
# Runs one test against each framework in turn, under the same limits, with a pause between them so the graphs
# separate. Watch http://localhost:3000 (dashboard "Plumber vs Slim vs Flight").
#
#   bench/putra/run.sh get     # test 1: GET /api/users, a static JSON list
#   bench/putra/run.sh post    # test 2: POST /api/users, a row saved in Postgres
set -euo pipefail
cd "$(dirname "$0")"

export TEST="${1:-get}"
docker compose up -d db prometheus grafana
# cAdvisor needs the Docker VM's own / mounted, which some Docker runtimes refuse: the run goes on without the app's
# CPU and memory graphs then.
docker compose up -d cadvisor || echo "cAdvisor did not start: no CPU and memory graphs for the app this run" >&2
for fw in plumber slim flight; do
    export APP_FRAMEWORK="$fw"
    docker compose up -d --build --force-recreate app
    for _ in $(seq 60); do
        docker compose exec -T app curl -fsS -o /dev/null http://localhost:8080/healthz 2>/dev/null && break
        sleep 1
    done
    docker compose exec -T app curl -fsS -o /dev/null http://localhost:8080/healthz || {
        echo "$fw: the app did not answer /healthz within 60 s" >&2
        docker compose logs --tail 20 app >&2
        exit 1
    }
    echo "$(date '+%H:%M:%S') $fw: $TEST ramp"
    docker compose run --rm k6 || true # a framework that fails the thresholds is a result, not a stop
    sleep "${PAUSE_S:-60}"
done
docker compose stop app

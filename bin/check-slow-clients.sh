#!/usr/bin/env bash
# Checks that slow uploads don't starve a running worker image. Run it by hand before a release: it is too
# timing-sensitive for CI. PHP reads a POST body before the app runs, so each upload holds a worker thread until its
# last byte arrives. <clients> uploads at 1 KB/s each (reconnecting when cut) must leave GET /up answering within 1 s.
# Start the image with --env GOMAXPROCS=1 (one CPU, as on Fly): it boots 3 threads, so on any host the 40 uploads
# need the threads FrankenPHP adds, up to max_threads (64).
# Usage: bin/check-slow-clients.sh <base-url> [clients, default 40] [seconds, default 10]
set -euo pipefail

base=${1:?usage: bin/check-slow-clients.sh <base-url> [clients] [seconds]}
clients=${2:-40}
seconds=${3:-10}
dir=$(mktemp -d)
head -c 500000 /dev/zero | tr '\0' a > "$dir/body"

pids=()
stop() {
    touch "$dir/stop"
    for pid in "${pids[@]}"; do pkill -P "$pid" 2> /dev/null || true; done
    wait 2> /dev/null || true
    rm -rf "$dir"
}
trap stop EXIT

for _ in $(seq "$clients"); do
    while [ ! -e "$dir/stop" ]; do
        curl --silent --output /dev/null --limit-rate 1K --header 'content-type: application/json' \
            --data-binary "@$dir/body" "$base/up" || true
    done 2> /dev/null &
    pids+=($!)
done

sleep 3 # time for the uploads to take their threads
answered=0
for _ in $(seq "$seconds"); do
    [ "$(curl --silent --output /dev/null --write-out '%{http_code}' --max-time 1 "$base/up" || true)" = 200 ] \
        && answered=$((answered + 1))
    sleep 1
done

echo "$clients slow uploads: GET /up answered $answered of $seconds times within 1 s"
[ "$answered" = "$seconds" ]

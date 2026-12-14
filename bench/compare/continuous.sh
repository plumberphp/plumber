#!/usr/bin/env sh
# Plumber vs Slim vs Flight, measured one sample at a time until the plan is done (see plan.php):
#
#   bench/compare/continuous.sh          (or: pnpm bench:compare)
#
# Every sample is its own process and its own result file in results/, written only when it finishes, so stopping
# and starting again resumes where it was: a crash loses one sample at most. A failed sample (wrong status, dropped
# requests, a crash) is a result and is recorded, never retried. After each sample report.php refreshes
# docs/.vitepress/bench-reference/compare.json, and the docs dev server shows the page filling in.
#
# It waits instead of measuring while macOS Low Power Mode is on or Docker is down. Run one at a time: two runs
# would measure each other.
#
# Before the first HTTP sample of a run, of every pass, and after any of those waits, it drives a raw hello server for
# a fixed time (measure.php warmup) and throws the numbers away: the first samples after a cold start or an idle
# period come out low for reasons outside PHP (Docker's VM, the CPU clock, the oha image). A restart warms up again.
set -u

cd "$(dirname "$0")"
mkdir -p results
log=results/continuous.log

if [ -f results/.lock ] && kill -0 "$(cat results/.lock)" 2>/dev/null; then
    echo "already running (pid $(cat results/.lock))" >&2
    exit 1
fi
# The numbers must describe packages/core as it is: the Composer path repository copies it at install time.
if ! diff -rq ../../packages/core/src vendor/plumberphp/core/src >/dev/null; then
    echo 'vendor/plumberphp/core is not packages/core: run `composer reinstall plumberphp/core` in bench/compare.' >&2
    exit 1
fi

if [ ! -x tools/phpbench/vendor/bin/phpbench ]; then
    echo 'PHPBench is missing: run `composer install` in bench/compare/tools/phpbench.' >&2
    exit 1
fi

echo $$ > results/.lock
trap 'rm -f results/.lock; docker rm -f bench-compare bench-compare-security >/dev/null 2>&1' EXIT
trap 'exit 130' INT TERM

note() {
    echo "$(date '+%H:%M:%S') $*" | tee -a "$log"
}

warmed= # the pass the discarded warm-up last ran for; empty = it is due

note "start: $(php plan.php status)"
if [ ! -s results/security.json ]; then
    note 'security checks'
    php security.php 2>> "$log" || note 'security checks failed: see the log'
fi
while :; do
    if [ "$(uname)" = Darwin ] && pmset -g | grep -Eq 'lowpowermode[[:space:]]+1'; then
        note 'Low Power Mode is on: waiting'
        warmed=
        sleep 60
        continue
    fi

    id=$(php plan.php next)
    [ -z "$id" ] && break

    file="results/$id.json"
    case "$id" in
        *"~http~"*)
            pass=${id%%~*}
            if [ "$warmed" != "$pass" ]; then
                timeout 300 php measure.php warmup > results/.warmup.tmp 2>> "$log"
                code=$?
                if [ "$code" -eq 75 ]; then
                    note 'Docker is not answering, waiting'
                    sleep 30
                    continue
                fi

                note "warm-up before $id (discarded): $(cat results/.warmup.tmp)"
                rm -f results/.warmup.tmp
                warmed=$pass
            fi
            ;;
    esac
    # 15 minutes is far beyond any sample: hitting it is a hang, and a hang is a result.
    timeout 900 php -d opcache.enable_cli=1 measure.php "$id" > "$file.tmp" 2>> "$log"
    code=$?
    if [ "$code" -eq 75 ]; then
        rm -f "$file.tmp"
        note "$id: Docker is not answering, waiting"
        warmed=
        sleep 30
        continue
    fi

    if [ "$code" -ne 0 ] || [ ! -s "$file.tmp" ]; then
        printf '{"error":"measure.php exited %s without a result"}\n' "$code" > "$file.tmp"
    fi

    mv "$file.tmp" "$file"
    php report.php 2>> "$log"
    note "$id $(php -r '$r = json_decode(file_get_contents($argv[1]), true); echo isset($r["error"]) ? "FAILED: " . $r["error"] : (isset($r["us"]) ? $r["us"] . " µs" : $r["rps"] . " req/s");' "$file")"
done

php report.php
note "done: $(php plan.php status)"

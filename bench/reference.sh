#!/usr/bin/env sh
# Measures the reference machine for the docs: the same two benchmarks the deploy runs, written to
# docs/.vitepress/bench-reference/, which is committed. The page shows these next to the deploy's numbers, with
# the machine and the commit they describe.
#
#   cd docs && pnpm bench:local
set -eu

cd "$(dirname "$0")/.."

if [ "$(uname)" = Darwin ] && pmset -g | grep -Eq 'lowpowermode[[:space:]]+1'; then
    echo 'Low Power Mode is on: it slows every number down. Turn it off and run again.' >&2
    exit 1
fi

# The numbers describe a commit, so the code they measure must be that commit.
if ! git diff --quiet HEAD -- src bench composer.lock; then
    echo 'src/, bench/ or composer.lock has uncommitted changes: commit them first.' >&2
    exit 1
fi

out=docs/.vitepress/bench-reference
mkdir -p "$out"
php -d opcache.enable_cli=1 bench/dispatch.php --json > "$out/dispatch.json"
php -d opcache.enable_cli=1 bench/router.php --json > "$out/router.json"
echo "Wrote $out/ for $(git rev-parse --short HEAD)."

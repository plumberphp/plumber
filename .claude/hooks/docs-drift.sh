#!/bin/sh
# Stop: public API under packages/*/src changed in the working tree but no docs surface did → ask once for a docs
# sync (plumber-docs-sync skill / docs-sync agent). Silent when the stop was already blocked once.
php -r 'exit(json_decode(stream_get_contents(STDIN))->stop_hook_active ?? false ? 1 : 0);' || exit 0
cd "$(dirname "$0")/../.." || exit 0

api=$(git diff HEAD -U0 -- ':(glob)packages/*/src/**' ':(exclude,glob)**/Internal/**' 2>/dev/null |
    grep -E '^[-+][[:space:]]*((final|abstract|readonly)[[:space:]]+)*((public|protected|class|interface|enum|trait)[[:space:]]|function[[:space:]]+[A-Za-z_]|case[[:space:]]+[A-Za-z_][A-Za-z0-9_]*[[:space:]]*[=;])' |
    head -1)
[ -n "$api" ] || exit 0

git diff HEAD --quiet -- docs ':(glob)packages/*/docs/**' ':(glob)packages/*/skills/**' ':(glob)packages/*/README.md' \
    ':(exclude)docs/.vitepress/dist' ':(exclude)docs/.vitepress/cache' 2>/dev/null || exit 0

printf '%s\n' '{"decision":"block","reason":"Public API under packages/*/src changed but no docs, README or skill did. Run the docs-sync agent (or the plumber-docs-sync skill) on the uncommitted diff, or say why no doc needs it."}'

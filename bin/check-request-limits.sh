#!/usr/bin/env bash
# Checks that a running image bounds request bodies (docker.yml runs it against every example image):
# - a body over the limit is refused with a 413 before it is read, whether it declares its length or is chunked;
# - a body under the limit reaches the app.
# Usage: bin/check-request-limits.sh <base-url> [limit-in-bytes, default 1000000: PHP_POST_MAX_SIZE=1M]
set -euo pipefail

base=${1:?usage: bin/check-request-limits.sh <base-url> [limit-in-bytes]}
limit=${2:-1000000}
dir=$(mktemp -d)
trap 'rm -rf "$dir"' EXIT
head -c 90000000 /dev/zero > "$dir/over"
head -c $((limit / 2)) /dev/zero > "$dir/under"

# Prints "<status> <bytes of body sent>". Every request goes to /up, which takes no body: the limit holds for any route.
send() { curl --silent --output /dev/null --write-out '%{http_code} %{size_upload}' --max-time 60 "$@" "$base/up" || true; }
fail() { echo "FAIL: $*" >&2; exit 1; }

read -r status sent <<< "$(send --header 'Expect: 100-continue' --form "f=@$dir/over")"
[ "$status" = 413 ] && [ "${sent%.*}" -eq 0 ] || fail "90 MB with a Content-Length: $status after $sent bytes, want 413 after 0"

# Chunked, the length is only known once the limit is crossed. curl counts what the socket buffers took before the
# 413 arrived too (a few MB, more through Docker Desktop's port forwarding): the server read only up to the limit.
read -r status sent <<< "$(send --header 'Expect: 100-continue' --header 'Transfer-Encoding: chunked' --form "f=@$dir/over")"
[ "$status" = 413 ] && [ "${sent%.*}" -lt 30000000 ] || fail "90 MB chunked: $status after $sent bytes, want 413 long before 90 MB"

read -r status sent <<< "$(send --form "f=@$dir/under")"
[ "$status" != 413 ] && [ "$status" != 000 ] || fail "$((limit / 2)) bytes: $status, want the app's answer"

echo "request limits ok: 413 over $limit bytes (declared or chunked), the app's answer ($status) under it"

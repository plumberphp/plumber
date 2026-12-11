#!/bin/sh
# PostToolUse (Edit|Write|MultiEdit): regenerate the example's route constants after a controller changed.
file=$(php -r 'echo json_decode(stream_get_contents(STDIN))->tool_input->file_path ?? "";')

case "$file" in
*/examples/app/src/Http/Controller/*.php)
    cd "$(dirname "$0")/../../examples/app" &&
        vendor/bin/plumber-codegen actions src/Http/Controller src/Generated 'App\Generated' >&2
    ;;
esac

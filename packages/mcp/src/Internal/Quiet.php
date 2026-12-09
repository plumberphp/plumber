<?php

declare(strict_types=1);

namespace Plumber\Mcp\Internal;

use Closure;

/**
 * Anything the app prints would corrupt the JSON-RPC stream on STDOUT.
 *
 * @internal used by AppTools and Cli
 */
final class Quiet
{
    /**
     * Runs $work and drops what it prints, along with any output buffer it opened and left open.
     *
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     */
    public static function run(Closure $work): mixed
    {
        $level = ob_get_level();
        ob_start();
        try {
            return $work();
        } finally {
            // Down to where we started, not just one: the work can leave a buffer open (or close ours).
            for ($open = ob_get_level(); $open > $level; $open--) {
                ob_end_clean();
            }
        }
    }
}

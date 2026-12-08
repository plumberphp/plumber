<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Runtime;

use Closure;
use Throwable;

/**
 * The runtimes' outermost guard. The app answers failures itself (ErrorMiddleware); this only catches what escapes
 * it: a pipeline that can't be built (a misconfigured container) or an emitter failure. Wrap each request in it
 * when you write a runtime of your own, so one bad request logs and answers 500 instead of taking the process down.
 */
final class LastResort
{
    /**
     * @param Closure(): void $serve
     */
    public static function serve(Closure $serve): void
    {
        try {
            $serve();
        } catch (Throwable $throwable) {
            error_log(sprintf(
                '[plumber] %s: %s in %s:%d',
                $throwable::class,
                addcslashes($throwable->getMessage(), characters: "\0..\37\177"),
                $throwable->getFile(),
                $throwable->getLine(),
            ));

            if (!headers_sent()) {
                http_response_code(500);
            }
        }
    }
}

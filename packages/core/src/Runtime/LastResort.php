<?php

declare(strict_types=1);

namespace Plumber\Runtime;

use Closure;
use Plumber\Http\Enum\Status;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The runtimes' outermost guard. The app answers failures itself (ErrorMiddleware); this only catches what escapes
 * it: a pipeline that can't be built (a misconfigured container) or an emitter failure. Wrap each request in it
 * when you write a runtime of your own, so one bad request logs and answers 500 instead of taking the process down.
 *
 * It logs through the app's logger when given one (a `critical` record with the exception), so these failures land
 * next to the rest; without one, or when that logger fails too, it writes one line through error_log().
 */
final class LastResort
{
    /**
     * @param Closure(): void $serve
     */
    public static function serve(Closure $serve, ?LoggerInterface $logger = null): void
    {
        try {
            $serve();
        } catch (Throwable $throwable) {
            self::log($throwable, $logger);

            if (!headers_sent()) {
                // Drop what the failed request set (a Set-Cookie, a Content-Type): the 500 is not that response.
                // http_response_code() would be ignored once a status line was sent with header().
                header_remove();
                header(
                    'HTTP/1.1 500 Internal Server Error',
                    replace: true,
                    response_code: Status::InternalServerError->value,
                );
            }
        }
    }

    private static function log(Throwable $throwable, ?LoggerInterface $logger): void
    {
        try {
            $logger?->critical('{class}: {message} in {file}:{line}', [
                'class' => $throwable::class,
                'message' => $throwable->getMessage(),
                'file' => $throwable->getFile(),
                'line' => $throwable->getLine(),
                'exception' => $throwable,
            ]);

            if ($logger !== null) {
                return;
            }
        } catch (Throwable) {
            // The logger failed as well: the error log is all that is left.
        }

        error_log(sprintf(
            '[plumber] %s: %s in %s:%d',
            $throwable::class,
            addcslashes($throwable->getMessage(), characters: "\0..\37\177"),
            $throwable->getFile(),
            $throwable->getLine(),
        ));
    }
}

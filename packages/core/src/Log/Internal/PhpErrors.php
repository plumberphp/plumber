<?php

declare(strict_types=1);

namespace Plumber\Log\Internal;

use ErrorException;
use Plumber\Runtime\Internal\RawHeaders;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Routes what PHP reports outside the exception system into the app's PSR-3 logger. A warning or notice becomes an
 * ErrorException, so inside a request it reaches ErrorMiddleware: a logged JSON 500 instead of a request that goes on
 * with a bad value. A deprecation is logged and the request goes on. An uncaught exception and a fatal error at
 * shutdown are logged as critical and, unless the response has started, answered with a bare 500 that drops the
 * headers sent through header() or setcookie(). The handlers hold only the logger: safe to register once at boot
 * in a worker.
 *
 * App::run() installs it, before the runtime serves the first request.
 *
 * @internal
 */
final readonly class PhpErrors
{
    private const int FATAL = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR;

    public function __construct(
        private LoggerInterface $logger,
    ) {}

    public function register(): void
    {
        set_error_handler($this->handleError(...));
        set_exception_handler($this->handleException(...));
        register_shutdown_function(function (): void {
            $this->handleFatal(error_get_last());
        });
    }

    /**
     * @throws ErrorException for everything except a deprecation and what error_reporting() or `@` silenced
     */
    public function handleError(int $severity, string $message, string $file, int $line): bool
    {
        // Masked or silenced with `@`: leave it to PHP's own handling.
        if ((error_reporting() & $severity) === 0) {
            return false;
        }

        if (($severity & (E_DEPRECATED | E_USER_DEPRECATED)) !== 0) {
            $this->logger->warning('{message} in {file}:{line}', [
                'message' => $message,
                'file' => $file,
                'line' => $line,
            ]);

            return true;
        }

        throw new ErrorException($message, 0, $severity, $file, $line);
    }

    public function handleException(Throwable $e): void
    {
        // With a handler set PHP no longer answers 500 itself: say so, as LastResort does. Once more at shutdown:
        // PHP frees $e only after this handler, and a destructor among its trace's arguments may set a cookie.
        RawHeaders::serverError();
        register_shutdown_function(RawHeaders::serverError(...));

        $this->logger->critical('Uncaught {class}: {message}', [
            'class' => $e::class,
            'message' => $e->getMessage(),
            'exception' => $e,
        ]);
    }

    /**
     * @param array{type: int, message: string, file: string, line: int}|null $error
     */
    public function handleFatal(?array $error): void
    {
        if ($error === null || ($error['type'] & self::FATAL) === 0) {
            return;
        }

        // PHP answers 500 only while the status is still 200: after a header('Location: ...') it would send a 302.
        RawHeaders::serverError();

        $this->logger->critical('Fatal error: {message} in {file}:{line}', [
            'message' => $error['message'],
            'file' => $error['file'],
            'line' => $error['line'],
        ]);
    }
}

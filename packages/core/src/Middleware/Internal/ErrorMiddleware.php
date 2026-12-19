<?php

declare(strict_types=1);

namespace Plumber\Middleware\Internal;

use Override;
use Plumber\Http\Enum\Status;
use Plumber\Http\Exception\HttpException;
use Plumber\Http\Message\Response;
use Plumber\Http\Message\Stream;
use Plumber\Http\Responder;
use Plumber\Runtime\Internal\RawHeaders;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Outermost middleware: turns every Throwable into a JSON `{"error": "..."}` response. An HttpException keeps its
 * status and headers; anything else is a 500. Unexpected failures are logged; debug mode adds exception details.
 * Headers set the PHP way (header(), setcookie()) are dropped: the answer carries only its own.
 *
 * @internal
 */
final readonly class ErrorMiddleware implements MiddlewareInterface
{
    public function __construct(
        private Responder $responder,
        private LoggerInterface $logger,
        private bool $debug = false,
    ) {}

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            return $handler->handle($request);
        } catch (Throwable $e) {
            $response = $this->answer($e, $request);
        }

        // Only now: freeing $e frees its trace's arguments, and a destructor among them may still set a cookie.
        unset($e);
        RawHeaders::drop();

        return $response;
    }

    private function answer(Throwable $e, ServerRequestInterface $request): ResponseInterface
    {
        try {
            return $this->render($e, $request);
        } catch (Throwable $renderFailure) {
            // The logger or the responder failed too: a bare 500 is all that is left. Name the original failure as
            // well, since the logger may never have recorded it. Control characters escaped: one line.
            error_log(sprintf(
                '[plumber] rendering an error failed: %s; the error was %s: %s in %s:%d',
                addcslashes($renderFailure->getMessage(), characters: "\0..\37\177"),
                $e::class,
                addcslashes($e->getMessage(), characters: "\0..\37\177"),
                $e->getFile(),
                $e->getLine(),
            ));

            // Not through the responder: its factories may be what failed.
            return new Response(
                500,
                ['Content-Type' => 'text/plain; charset=utf-8'],
                Stream::fromString('Internal Server Error'),
            );
        }
    }

    private function render(Throwable $e, ServerRequestInterface $request): ResponseInterface
    {
        $http = $e instanceof HttpException ? $e : null;
        $status = $http->status ?? Status::InternalServerError->value;

        // An HttpException is a deliberate answer (a 501 for an unknown method, a 503); log only real failures.
        if ($status >= 500 && ($http === null || $http->getPrevious() !== null)) {
            $this->logger->error('{method} {path} failed: {message}', [
                'method' => $request->getMethod(),
                'path' => $request->getUri()->getPath(),
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);
        }

        $body = ['error' => $http?->getMessage() ?? 'Internal Server Error'];
        if ($this->debug) {
            $body['exception'] = [
                'class' => $e::class,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => explode("\n", $e->getTraceAsString()),
            ];
        }

        return $this->responder->json($body, $status, $http->headers ?? []);
    }
}

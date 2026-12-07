<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Middleware;

use NandorDudas\Plumber\Http\Exception\HttpException;
use NandorDudas\Plumber\Http\Message\Response;
use NandorDudas\Plumber\Http\Message\Stream;
use NandorDudas\Plumber\Http\Responder;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Outermost middleware: turns every Throwable into a JSON `{"error": "..."}` response. An HttpException keeps its
 * status and headers; anything else is a 500. Unexpected failures are logged; debug mode adds exception details.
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
            try {
                return $this->render($e, $request);
            } catch (Throwable $renderFailure) {
                // The logger or the responder failed too: a bare 500 is all that is left.
                error_log(
                    '[plumber] rendering an error failed: '
                        . addcslashes($renderFailure->getMessage(), characters: "\0..\37\177"),
                );

                // Not through the responder: its factories may be what failed.
                return new Response(
                    500,
                    ['Content-Type' => 'text/plain; charset=utf-8'],
                    Stream::fromString('Internal Server Error'),
                );
            }
        }
    }

    private function render(Throwable $e, ServerRequestInterface $request): ResponseInterface
    {
        $http = $e instanceof HttpException ? $e : null;
        $status = $http->status ?? 500;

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

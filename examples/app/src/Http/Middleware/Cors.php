<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Plumber\Http\Enum\Method;
use Plumber\Http\Enum\Status;
use Psr\Http\Message\{
    ResponseFactoryInterface as ResponseFactory,
    ResponseInterface as Response,
    ServerRequestInterface as Request
};
use Psr\Http\Server\{MiddlewareInterface as Middleware, RequestHandlerInterface as Handler};

/**
 * CORS for the browsers of $origins. Outer middleware, so it answers a preflight OPTIONS before routing (no route
 * needed) and adds its headers to error responses too: the browser then lets the client read a 404 or a 500.
 */
final readonly class Cors implements Middleware
{
    /**
     * @param list<string> $origins the origins allowed to read responses, e.g. https://app.example.com
     */
    public function __construct(
        private array $origins,
        private ResponseFactory $responses,
    ) {}

    // #region process
    #[\Override]
    public function process(Request $request, Handler $handler): Response
    {
        $preflight =
            $request->getMethod() === Method::Options->value && $request->hasHeader('Access-Control-Request-Method');
        $response = $preflight
            ? $this->responses
                ->createResponse(Status::NoContent->value)
                ->withHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE')
                ->withHeader('Access-Control-Allow-Headers', 'Authorization, Content-Type')
                ->withHeader('Access-Control-Max-Age', '600')
            : $handler->handle($request);

        // An origin that isn't listed gets no Allow-Origin, so the browser blocks the response.
        $origin = $request->getHeaderLine('Origin');
        if (in_array($origin, $this->origins, strict: true)) {
            $response = $response->withHeader('Access-Control-Allow-Origin', $origin);
        }

        return $response->withAddedHeader('Vary', 'Origin');
    }

    // #endregion process
}

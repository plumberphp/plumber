<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Psr\Http\Server\{MiddlewareInterface as Middleware, RequestHandlerInterface as Handler};

/**
 * Global middleware: propagates a well-formed incoming X-Request-Id, or generates one, and
 * exposes it to handlers as the `request_id` attribute.
 *
 * The header goes on the responses the handler chain returns. The framework renders errors (404, 405, 401,
 * 400 and the 500s) around every global middleware, so those responses carry no id.
 */
final readonly class RequestId implements Middleware
{
    public const string ATTRIBUTE = 'request_id';

    #[\Override]
    public function process(Request $request, Handler $handler): Response
    {
        $id = $request->getHeaderLine('x-request-id');
        if (preg_match('/^[\w-]{1,64}$/', $id) !== 1) {
            $id = bin2hex(random_bytes(8));
        }

        return $handler->handle($request->withAttribute(self::ATTRIBUTE, $id))->withHeader('x-request-id', $id);
    }
}

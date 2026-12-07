<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Global middleware: propagates a well-formed incoming X-Request-Id, or generates one, and
 * exposes it to handlers as the `request_id` attribute.
 */
final readonly class RequestId implements MiddlewareInterface
{
    public const string ATTRIBUTE = 'request_id';

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $id = $request->getHeaderLine('x-request-id');
        if (preg_match('/^[\w-]{1,64}$/', $id) !== 1) {
            $id = bin2hex(random_bytes(8));
        }

        return $handler->handle($request->withAttribute(self::ATTRIBUTE, $id))->withHeader('x-request-id', $id);
    }
}

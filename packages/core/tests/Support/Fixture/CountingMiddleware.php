<?php

declare(strict_types=1);

namespace Plumber\Tests\Support\Fixture;

use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Counts the requests it has seen in a property, which is only right while it is built once per request. */
final class CountingMiddleware implements MiddlewareInterface
{
    private int $seen = 0;

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $handler->handle($request)->withHeader('X-Seen', (string) ++$this->seen);
    }
}

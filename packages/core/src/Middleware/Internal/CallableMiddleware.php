<?php

declare(strict_types=1);

namespace Plumber\Middleware\Internal;

use Closure;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * A closure as PSR-15 middleware.
 *
 * @internal
 */
final readonly class CallableMiddleware implements MiddlewareInterface
{
    /**
     * @param Closure(ServerRequestInterface, RequestHandlerInterface): ResponseInterface $middleware
     */
    public function __construct(
        private Closure $middleware,
    ) {}

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return ($this->middleware)($request, $handler);
    }
}

<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Middleware;

use Closure;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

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

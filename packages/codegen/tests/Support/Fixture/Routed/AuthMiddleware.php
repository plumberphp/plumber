<?php

declare(strict_types=1);

namespace Plumber\Codegen\Tests\Support\Fixture\Routed;

use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;

final class AuthMiddleware implements MiddlewareInterface
{
    #[Override]
    public function process(Request $request, Handler $handler): ResponseInterface
    {
        return $handler->handle($request);
    }
}

<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Tests\Support\Fixture;

use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Autowired middleware: records before/after into the container's Trace, tagging the response. */
final class TraceMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly Trace $trace,
    ) {}

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->trace->events[] = 'class:before';
        $response = $handler->handle($request);
        $this->trace->events[] = 'class:after';

        return $response->withAddedHeader('X-Trace', 'class');
    }
}

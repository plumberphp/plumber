<?php

declare(strict_types=1);

namespace App\Extension\RateLimit\Middleware;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Psr\Http\Server\{MiddlewareInterface as Middleware, RequestHandlerInterface as Handler};

/**
 * Caps how often a caller may open a stream. A stream lives up to a minute and holds a worker all that time, so
 * opens per window are the concurrent streams: a caller past the cap gets 429 instead of every worker. It counts
 * apart from Throttle, with its own, much lower, limit (RateLimiting binds both).
 */
final readonly class StreamThrottle implements Middleware
{
    public function __construct(
        private Throttle $throttle,
    ) {}

    #[\Override]
    public function process(Request $request, Handler $handler): Response
    {
        return $this->throttle->process($request, $handler);
    }
}

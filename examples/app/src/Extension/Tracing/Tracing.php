<?php

declare(strict_types=1);

namespace App\Extension\Tracing;

use App\Extension\Tracing\Middleware\TraceRequests;
use Plumber\App;
use Plumber\Container\Container;
use Plumber\Contract\ExtensionInterface;
use Psr\Log\LoggerInterface;

/**
 * W3C trace context for every request, error responses included:
 *
 *     $app->extend(new Tracing());               // with an access-log line per request
 *     $app->extend(new Tracing(log: false));     // headers and the request attribute only
 *
 * A handler reads $request->getAttribute(TraceContext::class) and sends ->header() as traceparent on its own
 * outgoing calls, so the next service continues the same trace.
 */
final readonly class Tracing implements ExtensionInterface
{
    public function __construct(
        private bool $log = true,
    ) {}

    #[\Override]
    public function register(App $app): void
    {
        // A factory, not an instance: the logger is resolved when the pipeline is built, so a LoggerInterface bound
        // after extend() is the one used.
        $log = $this->log;
        $app->container->set(
            TraceRequests::class,
            static fn(Container $c): TraceRequests => new TraceRequests($c->make(LoggerInterface::class), $log),
        );
        $app->outerMiddleware(TraceRequests::class);
    }
}

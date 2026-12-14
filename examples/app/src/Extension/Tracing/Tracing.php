<?php

declare(strict_types=1);

namespace App\Extension\Tracing;

use App\Extension\Tracing\Middleware\TraceRequests;
use Plumber\{App, Container\Container, Contract\ExtensionInterface as Extension};
use Psr\Log\LoggerInterface as Logger;

/**
 * W3C trace context for every request, error responses included:
 *
 *     $app->extend(new Tracing());               // with an access-log line per request
 *     $app->extend(new Tracing(log: false));     // headers and the request attribute only
 *
 * A handler reads $request->getAttribute(TraceContext::class) and sends ->header() as traceparent on its own
 * outgoing calls, so the next service continues the same trace.
 */
final readonly class Tracing implements Extension
{
    public function __construct(
        private bool $log = true,
    ) {}

    #[\Override]
    public function register(App $app): void
    {
        // A factory, not an instance: the logger is resolved when the pipeline is built, so a Logger bound
        // after extend() is the one used.
        $log = $this->log;
        $app->container->set(
            TraceRequests::class,
            static fn(Container $c): TraceRequests => new TraceRequests($c->make(Logger::class), $log),
        );
        $app->outerMiddleware(TraceRequests::class);
    }
}

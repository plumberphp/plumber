<?php

declare(strict_types=1);

namespace App\Extension\Tracing\Middleware;

use App\Extension\Tracing\ValueObject\TraceContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

/**
 * Puts the TraceContext on the request (attribute TraceContext::class) for handlers and outgoing calls, answers with
 * traceresponse and Server-Timing, and logs one line per request with the trace and span ids: the access log a
 * tracing backend can join with every other service's.
 *
 * Registered as outer middleware, so error responses are traced too; it must not throw.
 */
final readonly class TraceRequests implements MiddlewareInterface
{
    public function __construct(
        private LoggerInterface $logger,
        private bool $log = true,
    ) {}

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $started = hrtime(true);
        $trace = TraceContext::fromHeader($request->getHeaderLine('traceparent'));

        $response = $handler->handle($request->withAttribute(TraceContext::class, $trace));
        $milliseconds = round((hrtime(true) - $started) / 1e6, precision: 1);

        if ($this->log) {
            $this->logger->info('{method} {path} {status} {duration_ms}ms trace={trace_id} span={span_id}', [
                'method' => $request->getMethod(),
                'path' => $request->getUri()->getPath(),
                'status' => $response->getStatusCode(),
                'duration_ms' => $milliseconds,
                'trace_id' => $trace->traceId,
                'span_id' => $trace->spanId,
                'parent_id' => $trace->parentId,
            ]);
        }

        return $response
            ->withHeader('traceresponse', $trace->header())
            ->withHeader('Server-Timing', "app;dur={$milliseconds}");
    }
}

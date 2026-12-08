<?php

declare(strict_types=1);

namespace Plumber\FrankenPhp;

use InvalidArgumentException;
use Override;
use Plumber\Http\ServerRequestCreator;
use Plumber\Runtime\Contract\EmitterInterface;
use Plumber\Runtime\Contract\RuntimeInterface;
use Plumber\Runtime\LastResort;
use Plumber\Runtime\SapiEmitter;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Serves requests in a loop from a FrankenPHP worker script; the app is booted once and reused.
 *
 * Only run it from a script FrankenPHP loads as a worker: it calls frankenphp_handle_request(), which does not
 * exist elsewhere. Which script that is stays a deployment decision (see docker/caddy/worker.caddyfile in
 * plumberphp/plumber).
 */
final readonly class FrankenPhpWorkerRuntime implements RuntimeInterface
{
    /**
     * @param int $maxRequests restart the worker after this many requests (0 = until FrankenPHP stops it)
     *
     * @throws InvalidArgumentException when $maxRequests is negative
     */
    public function __construct(
        private int $maxRequests = 0,
        private ServerRequestCreator $requests = new ServerRequestCreator(),
        private EmitterInterface $emitter = new SapiEmitter(),
    ) {
        if ($maxRequests < 0) {
            throw new InvalidArgumentException('maxRequests must be 0 (no limit) or a positive number of requests.');
        }
    }

    #[Override]
    public function run(RequestHandlerInterface $handler): void
    {
        // One bad request must not take the worker down.
        $serve = function () use ($handler): void {
            LastResort::serve(function () use ($handler): void {
                $this->emitter->emit($handler->handle($this->requests->fromGlobals()));
            });
        };

        $handled = 0;

        do {
            $running = frankenphp_handle_request($serve);
            gc_collect_cycles();
        } while ($running && ($this->maxRequests === 0 || ++$handled < $this->maxRequests));
    }
}

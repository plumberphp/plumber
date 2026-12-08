<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\FrankenPhp;

use NandorDudas\Plumber\Http\ServerRequestCreator;
use NandorDudas\Plumber\Runtime\Contract\EmitterInterface;
use NandorDudas\Plumber\Runtime\Contract\RuntimeInterface;
use NandorDudas\Plumber\Runtime\LastResort;
use NandorDudas\Plumber\Runtime\SapiEmitter;
use Override;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Serves requests in a loop from a FrankenPHP worker script; the app is booted once and reused.
 *
 * Only run it from a script FrankenPHP loads as a worker: it calls frankenphp_handle_request(), which does not
 * exist elsewhere. Which script that is stays a deployment decision (see plumber-php's docker/caddy/worker.caddyfile).
 */
final readonly class FrankenPhpWorkerRuntime implements RuntimeInterface
{
    /**
     * @param int $maxRequests restart the worker after this many requests (0 = until FrankenPHP stops it)
     */
    public function __construct(
        private int $maxRequests = 0,
        private ServerRequestCreator $requests = new ServerRequestCreator(),
        private EmitterInterface $emitter = new SapiEmitter(),
    ) {}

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
        } while ($running && ($this->maxRequests <= 0 || ++$handled < $this->maxRequests));
    }
}

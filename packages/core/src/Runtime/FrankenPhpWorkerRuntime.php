<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Runtime;

use NandorDudas\Plumber\Http\ServerRequestCreator;
use NandorDudas\Plumber\Runtime\Contract\EmitterInterface;
use NandorDudas\Plumber\Runtime\Contract\RuntimeInterface;
use Override;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * Serves requests in a loop from a FrankenPHP worker script; the app is booted once and reused.
 *
 * Only run it from a script FrankenPHP loads as a worker: it calls frankenphp_handle_request(), which does not
 * exist elsewhere. Which script that is stays a deployment decision (see docker/caddy/worker.caddyfile).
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
        $serve = function () use ($handler): void {
            try {
                $this->emitter->emit($handler->handle($this->requests->fromGlobals()));
            } catch (Throwable $throwable) {
                // One bad request must not take the worker down.
                error_log(sprintf(
                    '[plumber] %s: %s in %s:%d',
                    $throwable::class,
                    $throwable->getMessage(),
                    $throwable->getFile(),
                    $throwable->getLine(),
                ));

                if (!headers_sent()) {
                    http_response_code(500);
                }
            }
        };

        $handled = 0;

        do {
            $running = frankenphp_handle_request($serve);
            gc_collect_cycles();
        } while ($running && ($this->maxRequests <= 0 || ++$handled < $this->maxRequests));
    }
}

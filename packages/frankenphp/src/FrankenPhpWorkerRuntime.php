<?php

declare(strict_types=1);

namespace Plumber\FrankenPhp;

use InvalidArgumentException;
use LogicException;
use Override;
use Plumber\Http\ServerRequestCreator;
use Plumber\Runtime\Contract\EmitterInterface;
use Plumber\Runtime\Contract\RuntimeInterface;
use Plumber\Runtime\LastResort;
use Plumber\Runtime\SapiEmitter;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

/**
 * Serves requests in a loop from a FrankenPHP worker script; the app is booted once and reused.
 *
 * Only run it from a script FrankenPHP loads as a worker: it calls frankenphp_handle_request(), which does not
 * exist elsewhere. Which script that is stays a deployment decision (see https://plumberphp.dev/frankenphp/).
 */
final readonly class FrankenPhpWorkerRuntime implements RuntimeInterface
{
    /**
     * @param int $maxRequests restart the worker after this many requests (0 = until FrankenPHP stops it)
     * @param ServerRequestCreator $requests builds each request from the superglobals FrankenPHP resets for it
     * @param EmitterInterface $emitter sends each response
     *
     * @throws InvalidArgumentException when $maxRequests is negative
     */
    public function __construct(
        private int $maxRequests = 0,
        private ServerRequestCreator $requests = new ServerRequestCreator(),
        private EmitterInterface $emitter = new SapiEmitter(),
    ) {
        if ($maxRequests < 0) {
            throw new InvalidArgumentException(sprintf(
                'maxRequests must be 0 (no limit) or a positive number of requests, got %d.',
                $maxRequests,
            ));
        }
    }

    /**
     * @param LoggerInterface|null $logger where a failure outside the app is logged (App::run() passes the app's;
     *                                     without one: error_log())
     *
     * @throws LogicException when the script is not running inside a FrankenPHP worker
     */
    #[Override]
    public function run(RequestHandlerInterface $handler, ?LoggerInterface $logger = null): void
    {
        if (!function_exists('frankenphp_handle_request')) {
            throw new LogicException(
                'FrankenPhpWorkerRuntime must run in a script FrankenPHP loads as a worker: frankenphp_handle_request() '
                . 'is not available here. Use Plumber\\Runtime\\SapiRuntime for php-fpm, the built-in server or classic mode.',
            );
        }

        // One bad request must not take the worker down.
        $serve = function () use ($handler, $logger): void {
            LastResort::serve(function () use ($handler): void {
                $this->emitter->emit($handler->handle($this->requests->fromGlobals()));
            }, $logger);
        };

        $handled = 0;

        do {
            $running = frankenphp_handle_request($serve);
            gc_collect_cycles();
        } while ($running && ($this->maxRequests === 0 || ++$handled < $this->maxRequests));
    }
}

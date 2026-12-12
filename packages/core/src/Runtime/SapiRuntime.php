<?php

declare(strict_types=1);

namespace Plumber\Runtime;

use Override;
use Plumber\Http\ServerRequestCreator;
use Plumber\Runtime\Contract\EmitterInterface;
use Plumber\Runtime\Contract\RuntimeInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

/**
 * Classic one-request-per-process runtime (php-fpm, mod_php, the built-in server, FrankenPHP without a worker).
 * Pass the app's logger as `$logger` and a failure outside the app is logged there, not through error_log().
 */
final readonly class SapiRuntime implements RuntimeInterface
{
    public function __construct(
        private ServerRequestCreator $requests = new ServerRequestCreator(),
        private EmitterInterface $emitter = new SapiEmitter(),
        private ?LoggerInterface $logger = null,
    ) {}

    #[Override]
    public function run(RequestHandlerInterface $handler): void
    {
        LastResort::serve(function () use ($handler): void {
            $this->emitter->emit($handler->handle($this->requests->fromGlobals()));
        }, $this->logger);
    }
}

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
 * Classic one-request-per-process runtime (php-fpm, mod_php, the built-in server, FrankenPHP without a worker), the
 * one App::run() uses by default. A failure outside the app goes to the logger run() is given, App::run() passes the
 * app's, else through error_log().
 */
final readonly class SapiRuntime implements RuntimeInterface
{
    public function __construct(
        private ServerRequestCreator $requests = new ServerRequestCreator(),
        private EmitterInterface $emitter = new SapiEmitter(),
    ) {}

    #[Override]
    public function run(RequestHandlerInterface $handler, ?LoggerInterface $logger = null): void
    {
        LastResort::serve(function () use ($handler): void {
            $this->emitter->emit($handler->handle($this->requests->fromGlobals()));
        }, $logger);
    }
}

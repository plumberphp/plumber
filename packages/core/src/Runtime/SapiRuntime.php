<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Runtime;

use NandorDudas\Plumber\Http\ServerRequestCreator;
use NandorDudas\Plumber\Runtime\Contract\EmitterInterface;
use NandorDudas\Plumber\Runtime\Contract\RuntimeInterface;
use NandorDudas\Plumber\Runtime\Internal\LastResort;
use Override;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Classic one-request-per-process runtime (php-fpm, mod_php, the built-in server, FrankenPHP without a worker).
 */
final readonly class SapiRuntime implements RuntimeInterface
{
    public function __construct(
        private ServerRequestCreator $requests = new ServerRequestCreator(),
        private EmitterInterface $emitter = new SapiEmitter(),
    ) {}

    #[Override]
    public function run(RequestHandlerInterface $handler): void
    {
        LastResort::serve(function () use ($handler): void {
            $this->emitter->emit($handler->handle($this->requests->fromGlobals()));
        });
    }
}

<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Runtime\Contract;

use Psr\Http\Server\RequestHandlerInterface;

/**
 * Feeds requests from the host environment to a handler and emits its responses.
 */
interface RuntimeInterface
{
    public function run(RequestHandlerInterface $handler): void;
}

<?php

declare(strict_types=1);

namespace Plumber\Runtime\Contract;

use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

/**
 * Feeds requests from the host environment to a handler and emits its responses. A failure that escapes the handler
 * goes to `$logger` (App::run() passes the app's), or to error_log() without one; wrap each request in LastResort.
 */
interface RuntimeInterface
{
    public function run(RequestHandlerInterface $handler, ?LoggerInterface $logger = null): void;
}

<?php

declare(strict_types=1);

namespace Plumber\Redis\Middleware;

use Override;
use Plumber\Redis\Internal\Session;
use Predis\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * For worker mode, where one Redis connection serves every request: after each request it ends what the request left
 * on the connection (an open MULTI, WATCHed keys, another SELECTed database), so the next one starts where the DSN put
 * it. A connection it can't vouch for (subscribed, replies out of step, a failed reset, a cluster or replication
 * connection) is dropped, and Predis reconnects on the next command. One round trip per request once the connection
 * is open, none before. Register it before any other outer middleware, an extension's included: the first registered
 * runs outermost, so its reset comes after everything else the request ran.
 *
 * ```php
 * $app->outerMiddleware(ResetConnection::class);
 * ```
 */
final readonly class ResetConnection implements MiddlewareInterface
{
    public function __construct(
        private ClientInterface $redis,
    ) {}

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            return $handler->handle($request);
        } finally {
            Session::reset($this->redis);
        }
    }
}

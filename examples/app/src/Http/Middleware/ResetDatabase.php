<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Plumber\Database\Contract\DatabaseInterface as Database;
use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Psr\Http\Server\{MiddlewareInterface as Middleware, RequestHandlerInterface as Handler};

/**
 * Global middleware, the outermost: resets the database session after every request, so a worker hands the next
 * request a clean connection (no transaction left open; on PostgreSQL, no session setting, role or advisory lock
 * either). The `finally` runs when a later middleware or the handler throws, too. A request that never queried
 * costs nothing: reset() leaves a connection that was never opened alone.
 */
final readonly class ResetDatabase implements Middleware
{
    public function __construct(
        private Database $db,
    ) {}

    #[\Override]
    public function process(Request $request, Handler $handler): Response
    {
        try {
            return $handler->handle($request);
        } finally {
            $this->db->reset();
        }
    }
}

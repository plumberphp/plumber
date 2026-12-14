<?php

declare(strict_types=1);

namespace Plumber\Database\Contract;

use LogicException;
use PDOException;

interface ConnectionInterface
{
    public bool $isConnected { get; }

    /**
     * @throws PDOException when the server can't be reached: infrastructure, not an expected failure.
     */
    public function connect(): void;

    /**
     * Rolls back what the connection left open, and closes it; the next query connects again.
     *
     * @throws LogicException inside transaction() or lock(): the rest of the work would run outside the transaction
     * or without the lock
     */
    public function disconnect(): void;

    /**
     * Ends what the last request left on the connection, to call between two requests of a worker: rolls back a
     * transaction the app began itself (a raw BEGIN), then asks the driver to reset the session. Keeps the
     * connection, and with it the prepared statements. No connection, no round trip. What survives depends on the
     * driver: see the Workers and production page.
     *
     * A connection that is gone, or that the reset fails on, is dropped instead: the next query reconnects to a clean
     * session, so this never throws for either. Any other Throwable is a defect, and propagates.
     *
     * @throws LogicException inside transaction() or lock(): it would end the work's transaction or lock
     */
    public function reset(): void;
}

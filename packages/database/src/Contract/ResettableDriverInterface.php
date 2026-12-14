<?php

declare(strict_types=1);

namespace Plumber\Database\Contract;

use PDO;
use PDOException;

/**
 * A driver that can clear what a request leaves on the session (settings, locks, subscriptions) without a new
 * connection. Optional: Database::reset() only rolls back for a driver that doesn't implement it.
 */
interface ResettableDriverInterface extends DriverInterface
{
    /**
     * Returns $pdo's session to what a new connection has, as far as the server allows without reconnecting, in as
     * few round trips as it can. Database::reset() calls it with no transaction open and keeps the prepared
     * statements it holds, so don't deallocate them. Name in the docs what it leaves behind.
     *
     * @throws PDOException when the connection is gone or the reset failed: Database drops the connection then
     */
    public function reset(PDO $pdo): void;
}

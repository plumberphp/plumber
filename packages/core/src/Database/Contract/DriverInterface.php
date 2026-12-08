<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Database\Contract;

use PDO;
use PDOException;

/**
 * What Database needs from a database server: a connection, and a way to tell a dead connection from a failed
 * statement. Implement it to support another PDO driver; Database handles the rest.
 */
interface DriverInterface
{
    /**
     * Opens a new connection. Database turns exceptions on (PDO::ERRMODE_EXCEPTION) whatever the options say.
     *
     * @throws PDOException when the server can't be reached
     */
    public function connect(): PDO;

    /**
     * Whether $e means the connection is gone (server restart, idle timeout), so Database drops it and reconnects
     * instead of failing every later query in a long-lived worker.
     */
    public function isConnectionLost(PDOException $e): bool;
}

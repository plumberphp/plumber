<?php

declare(strict_types=1);

namespace Plumber\Database\Contract;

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

    /**
     * Whether $e is this server's own signal that the parameters don't match the statement's placeholders (the
     * wrong count, or a name no placeholder has), which Database reports as an InvalidArgumentException rather than
     * a raw PDOException. The standard HY093 is already recognised, so report only the server-specific variant, if
     * any; return `false` when the server has none.
     */
    public function isParameterMismatch(PDOException $e): bool;

    /**
     * Takes the named advisory lock for $pdo's connection, without waiting: Database polls until its timeout. The
     * lock must end with the connection, so a crashed worker can't hold it forever.
     *
     * @return bool whether the lock was taken
     */
    public function tryLock(PDO $pdo, string $name): bool;

    /**
     * Releases a lock tryLock() took on $pdo.
     */
    public function unlock(PDO $pdo, string $name): void;
}

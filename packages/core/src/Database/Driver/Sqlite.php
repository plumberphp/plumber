<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Database\Driver;

use NandorDudas\Plumber\Database\Contract\DriverInterface;
use NandorDudas\Plumber\Database\Database;
use Override;
use PDO;
use PDOException;

/**
 * SQLite, through pdo_sqlite: a file, or a private in-memory database (the default) for tests and scripts. Foreign
 * keys are enforced (SQLite leaves them off), so a broken reference is a ConstraintViolation like on a server.
 */
final readonly class Sqlite implements DriverInterface
{
    /**
     * @param array<int, mixed> $options PDO attributes, merged over Database::PDO_DEFAULTS; PDO::ATTR_TIMEOUT is how
     * long a write waits for a lock
     */
    public function __construct(
        public string $path = ':memory:',
        public array $options = [],
    ) {}

    #[Override]
    public function connect(): PDO
    {
        $pdo = new PDO("sqlite:{$this->path}", options: $this->options + Database::PDO_DEFAULTS);
        $pdo->exec('PRAGMA foreign_keys = ON');

        return $pdo;
    }

    /**
     * A file has no connection to lose.
     */
    #[Override]
    public function isConnectionLost(PDOException $e): bool
    {
        return false;
    }
}

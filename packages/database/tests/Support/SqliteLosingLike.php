<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Database\Tests\Support;

use NandorDudas\Plumber\Database\Contract\DriverInterface;
use NandorDudas\Plumber\Database\Driver\Sqlite;
use Override;
use PDO;
use PDOException;

/**
 * Connects to an in-memory sqlite, but tells lost connections apart like $server: pairs with ScriptedPdo to replay
 * a server's dropped connection without the server.
 */
final readonly class SqliteLosingLike implements DriverInterface
{
    public function __construct(
        private DriverInterface $server,
    ) {}

    #[Override]
    public function connect(): PDO
    {
        return new Sqlite()->connect();
    }

    #[Override]
    public function isConnectionLost(PDOException $e): bool
    {
        return $this->server->isConnectionLost($e);
    }
}

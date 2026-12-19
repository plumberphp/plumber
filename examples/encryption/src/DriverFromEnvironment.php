<?php

declare(strict_types=1);

namespace Marketplace;

use InvalidArgumentException;
use PDO;
use Plumber\Database\Contract\DriverInterface;
use Plumber\Database\Driver\MySql;
use Plumber\Database\Driver\Postgres;
use Plumber\Database\Driver\Sqlite;

/** DB_DRIVER picks the server: sqlite (DB_PATH), mysql (MySQL or MariaDB) or pgsql, both read from DB_* settings. */
final class DriverFromEnvironment
{
    /**
     * @param array<string, string>|null $env defaults to getenv()
     *
     * @throws InvalidArgumentException when DB_DRIVER or a DB_* setting is wrong: the app must not start.
     */
    public static function make(#[\SensitiveParameter] ?array $env = null): DriverInterface
    {
        $env ??= getenv();

        return match (
            $env['DB_DRIVER']
            ?? 'sqlite'
        ) {
            // a write waits up to 5 s for another worker's
            'sqlite' => new Sqlite(Sqlite::fromEnvironment($env)->path, [PDO::ATTR_TIMEOUT => 5]),
            'mysql' => MySql::fromEnvironment($env),
            'pgsql' => Postgres::fromEnvironment($env),
            default => throw new InvalidArgumentException('DB_DRIVER must be sqlite, mysql or pgsql.'),
        };
    }
}

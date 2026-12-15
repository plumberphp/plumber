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

        return match ($env['DB_DRIVER'] ?? 'sqlite') {
            'sqlite' => new Sqlite(
                ($env['DB_PATH'] ?? '') !== '' ? $env['DB_PATH'] : throw new InvalidArgumentException('Set DB_PATH.'),
                [PDO::ATTR_TIMEOUT => 5], // a write waits up to 5 s for another worker's
            ),
            'mysql' => MySql::fromEnvironment($env)->expect('DB_* settings for MySQL or MariaDB'),
            'pgsql' => Postgres::fromEnvironment($env)->expect('DB_* settings for PostgreSQL'),
            default => throw new InvalidArgumentException('DB_DRIVER must be sqlite, mysql or pgsql.'),
        };
    }
}

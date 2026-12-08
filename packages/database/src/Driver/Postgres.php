<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Database\Driver;

use InvalidArgumentException;
use NandorDudas\Plumber\Database\Contract\DriverInterface;
use NandorDudas\Plumber\Database\Database;
use NandorDudas\Plumber\Database\Error\InvalidSetting;
use NandorDudas\Plumber\Database\Error\MissingSetting;
use NandorDudas\Result\Result;
use Override;
use PDO;
use PDOException;

use function NandorDudas\Result\err;
use function NandorDudas\Result\ok;

/**
 * PostgreSQL, through pdo_pgsql. lastInsertId() needs no sequence name: it returns LASTVAL().
 */
final class Postgres implements DriverInterface
{
    // admin_shutdown (pg_terminate_backend), crash_shutdown, cannot_connect_now (starting up or shutting down),
    // idle_session_timeout
    private const array CONNECTION_LOST = ['57P01', '57P02', '57P03', '57P05'];

    // PGRES_FATAL_ERROR: with SQLSTATE HY000, libpq failed on its side ("server closed the connection
    // unexpectedly", "no connection to the server") and no server error came back.
    private const int CLIENT_FAILURE = 7;

    // Each would add a connection parameter of its own: pdo_pgsql turns ";" into a space for libpq, which splits
    // parameters on whitespace and reads quotes and backslashes as escapes.
    private const string UNSAFE = '/[;\s\'\\\\]/';

    private const string UNSAFE_REASON = 'must not contain ";", whitespace, quotes or backslashes';

    public string $dsn {
        get => "pgsql:host={$this->host};port={$this->port};dbname={$this->database}";
    }

    /**
     * @param array<int, mixed> $options PDO attributes, merged over Database::PDO_DEFAULTS; PDO::ATTR_TIMEOUT is
     * libpq's connect_timeout
     *
     * @throws InvalidArgumentException when $host or $database holds a ";", whitespace, a quote or a backslash, which
     * would add a connection parameter of its own (pdo_pgsql turns ";" into a space for libpq)
     */
    public function __construct(
        public readonly string $database,
        public readonly string $username,
        #[\SensitiveParameter]
        public readonly string $password,
        public readonly string $host = 'localhost',
        public readonly int $port = 5432,
        public readonly array $options = [PDO::ATTR_TIMEOUT => 10],
    ) {
        $unsafe = self::firstUnsafe(['host' => $host, 'database' => $database]);
        if ($unsafe !== null) {
            throw new InvalidArgumentException("{$unsafe} " . self::UNSAFE_REASON . '.');
        }
    }

    /**
     * Reads DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME and DB_PASSWORD. An empty password is allowed; a missing one
     * isn't.
     *
     * @param array<string, string>|null $env defaults to getenv()
     *
     * @return Result<self, MissingSetting|InvalidSetting>
     */
    public static function fromEnvironment(?array $env = null): Result
    {
        $env ??= getenv();
        foreach (['DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'] as $name) {
            if (!array_key_exists($name, $env)) {
                return err(new MissingSetting($name));
            }
        }

        $host = $env['DB_HOST'] ?? 'localhost';
        $unsafe = self::firstUnsafe(['DB_HOST' => $host, 'DB_DATABASE' => $env['DB_DATABASE']]);
        if ($unsafe !== null) {
            return err(new InvalidSetting($unsafe, self::UNSAFE_REASON));
        }

        $port = filter_var($env['DB_PORT'] ?? '5432', FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65_535],
        ]);
        if ($port === false) {
            return err(new InvalidSetting('DB_PORT', 'must be a port number, 1 to 65535'));
        }

        return ok(new self($env['DB_DATABASE'], $env['DB_USERNAME'], $env['DB_PASSWORD'], $host, $port));
    }

    #[Override]
    public function connect(): PDO
    {
        return new PDO($this->dsn, $this->username, $this->password, $this->options + Database::PDO_DEFAULTS);
    }

    #[Override]
    public function isConnectionLost(PDOException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());

        return (
            $sqlState === 'HY000'
            && ($e->errorInfo[1] ?? null) === self::CLIENT_FAILURE
            || str_starts_with($sqlState, '08') // SQLSTATE class 08: connection exception
            || in_array($sqlState, self::CONNECTION_LOST, strict: true)
        );
    }

    /**
     * A session-level advisory lock, keyed by a 64-bit hash of $name (PostgreSQL 11+), scoped to the database.
     */
    #[Override]
    public function tryLock(PDO $pdo, string $name): bool
    {
        $statement = $pdo->prepare('SELECT CAST(pg_try_advisory_lock(hashtextextended(?, 0)) AS integer)');
        $statement->execute([$name]);

        return (int) $statement->fetchColumn() === 1;
    }

    #[Override]
    public function unlock(PDO $pdo, string $name): void
    {
        $pdo->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$name]);
    }

    /**
     * @param array<string, string> $values
     *
     * @return string|null the name of the first value with an UNSAFE character
     */
    private static function firstUnsafe(array $values): ?string
    {
        foreach ($values as $name => $value) {
            if (preg_match(self::UNSAFE, $value) === 1) {
                return $name;
            }
        }

        return null;
    }
}

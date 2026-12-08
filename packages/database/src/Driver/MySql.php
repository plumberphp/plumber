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
 * MySQL and MariaDB, through pdo_mysql.
 */
final class MySql implements DriverInterface
{
    // Server has gone away, lost connection during query, disconnected for inactivity (MariaDB).
    private const array CONNECTION_LOST = [2006, 2013, 4031];

    // A ";" would add a DSN parameter of its own.
    private const string UNSAFE = '/;/';

    private const string UNSAFE_REASON = 'must not contain ";"';

    public string $dsn {
        get => "mysql:host={$this->host};port={$this->port};dbname={$this->database};charset={$this->charset}";
    }

    /**
     * @param array<int, mixed> $options PDO attributes, merged over Database::PDO_DEFAULTS
     *
     * @throws InvalidArgumentException when $host, $database or $charset holds a ";", which would add a DSN
     * parameter of its own
     */
    public function __construct(
        public readonly string $database,
        public readonly string $username,
        #[\SensitiveParameter]
        public readonly string $password,
        public readonly string $host = 'localhost',
        public readonly int $port = 3306,
        public readonly string $charset = 'utf8mb4',
        public readonly array $options = [PDO::ATTR_TIMEOUT => 10],
    ) {
        $unsafe = self::firstUnsafe(['host' => $host, 'database' => $database, 'charset' => $charset]);
        if ($unsafe !== null) {
            throw new InvalidArgumentException("{$unsafe} " . self::UNSAFE_REASON . '.');
        }
    }

    /**
     * Reads DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD and DB_CHARSET. An empty password is allowed; a
     * missing one isn't.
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
        $charset = $env['DB_CHARSET'] ?? 'utf8mb4';
        $unsafe = self::firstUnsafe([
            'DB_HOST' => $host,
            'DB_DATABASE' => $env['DB_DATABASE'],
            'DB_CHARSET' => $charset,
        ]);
        if ($unsafe !== null) {
            return err(new InvalidSetting($unsafe, self::UNSAFE_REASON));
        }

        $port = filter_var($env['DB_PORT'] ?? '3306', FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65_535],
        ]);
        if ($port === false) {
            return err(new InvalidSetting('DB_PORT', 'must be a port number, 1 to 65535'));
        }

        return ok(new self($env['DB_DATABASE'], $env['DB_USERNAME'], $env['DB_PASSWORD'], $host, $port, $charset));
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

        // SQLSTATE class 08: connection exception
        return (
            in_array($e->errorInfo[1] ?? null, self::CONNECTION_LOST, strict: true) || str_starts_with($sqlState, '08')
        );
    }

    #[Override]
    public function tryLock(PDO $pdo, string $name): bool
    {
        $statement = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $statement->execute([$this->lockName($name)]);

        // NULL on an error (the thread was killed)
        return (int) $statement->fetchColumn() === 1;
    }

    #[Override]
    public function unlock(PDO $pdo, string $name): void
    {
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$this->lockName($name)]);
    }

    /**
     * GET_LOCK names are server-wide and at most 64 characters: scope them to the database, and hash the long ones.
     */
    private function lockName(string $name): string
    {
        $scoped = "{$this->database}:{$name}";

        return strlen($scoped) > 64 ? sha1($scoped) : $scoped;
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

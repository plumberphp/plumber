<?php

declare(strict_types=1);

namespace Plumber\Database\Driver;

use Override;
use PDO;
use Pdo\Mysql as PdoMysql;
use PDOException;
use Plumber\Database\Contract\DriverInterface;
use Plumber\Database\Database;
use Plumber\Database\Exception\InvalidConfiguration;
use Plumber\Database\Internal\Tls;

/**
 * MySQL and MariaDB, through pdo_mysql. The password is kept in a SensitiveParameterValue, so dumping, logging or
 * serializing the driver never shows it.
 */
final class MySql implements DriverInterface
{
    // Seconds to wait for the server to accept the connection, unless $options sets PDO::ATTR_TIMEOUT.
    private const int CONNECT_TIMEOUT = 10;

    // Server has gone away, lost connection during query, connection killed (MariaDB), lost connection (the client's
    // extended form of 2013), disconnected for inactivity (MariaDB).
    private const array CONNECTION_LOST = [2_006, 2_013, 1_927, 2_055, 4_031];

    // A ";" would add a DSN parameter of its own; pdo_mysql reads the DSN as a C string, so a NUL would cut off the rest.
    private const string UNSAFE = '/[;\x00]/';

    private const string UNSAFE_REASON = 'must not contain ";" or NUL bytes';

    public string $dsn {
        get => "mysql:host={$this->host};port={$this->port};dbname={$this->database};charset={$this->charset}";
    }

    /**
     * The PDO attributes connect() passes: $options over the TLS settings, the connect timeout, FOUND_ROWS and
     * Database::PDO_DEFAULTS.
     *
     * @var array<int, mixed>
     */
    public array $attributes {
        get => $this->options
            + $this->tls()
            + [PDO::ATTR_TIMEOUT => self::CONNECT_TIMEOUT, PdoMysql::ATTR_FOUND_ROWS => true]
            + Database::PDO_DEFAULTS;
    }

    private \SensitiveParameterValue $password;

    /**
     * @param ?string $sslCa path to the CA bundle that signed the server's certificate: connects over TLS and
     * verifies the certificate. Null connects without TLS, to any host: only fromEnvironment() refuses that for a host
     * off this machine.
     * @param array<int, mixed> $options PDO attributes, merged over the TLS settings, a 10-second connect timeout
     * (PDO::ATTR_TIMEOUT), Pdo\Mysql::ATTR_FOUND_ROWS (on: execute() counts the rows an UPDATE matched, as PostgreSQL
     * and SQLite do, not only the ones it changed) and Database::PDO_DEFAULTS
     *
     * @throws InvalidConfiguration when $host, $database or $charset holds a ";", which would add a DSN parameter of
     * its own, or a NUL byte, which would cut the DSN short
     */
    public function __construct(
        public readonly string $database,
        public readonly string $username,
        #[\SensitiveParameter]
        string $password,
        public readonly string $host = 'localhost',
        public readonly int $port = 3_306,
        public readonly string $charset = 'utf8mb4',
        public readonly array $options = [],
        public readonly ?string $sslCa = null,
    ) {
        $this->password = new \SensitiveParameterValue($password);
        $unsafe = self::firstUnsafe(['host' => $host, 'database' => $database, 'charset' => $charset]);
        if ($unsafe !== null) {
            throw InvalidConfiguration::invalidArgument($unsafe, self::UNSAFE_REASON);
        }
    }

    /**
     * Reads DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD, DB_CHARSET, DB_SSL_CA (a CA bundle: TLS with a
     * verified server certificate) and DB_SSLMODE (`verify` requires DB_SSL_CA; `disable` turns TLS off, and throws
     * next to one). With neither, it connects without TLS to localhost, a loopback address or an empty DB_HOST (the
     * client's default), and throws for any other host. An empty DB_SSL_CA or DB_SSLMODE counts as unset; an empty
     * password is allowed, a missing one isn't.
     *
     * @param array<string, string>|null $env defaults to getenv()
     *
     * @throws InvalidConfiguration naming the first variable that is missing or unusable, or DB_SSL_CA for a host off
     * this machine with neither DB_SSL_CA nor DB_SSLMODE
     */
    public static function fromEnvironment(?array $env = null): self
    {
        $env ??= getenv();
        foreach (['DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'] as $name) {
            if (!array_key_exists($name, $env)) {
                throw InvalidConfiguration::missingVariable($name);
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
            throw InvalidConfiguration::invalidVariable($unsafe, self::UNSAFE_REASON);
        }

        $port = filter_var($env['DB_PORT'] ?? '3306', FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65_535],
        ]);
        if ($port === false) {
            throw InvalidConfiguration::invalidVariable('DB_PORT', 'must be a port number, 1 to 65535');
        }

        $sslCa = ($env['DB_SSL_CA'] ?? '') === '' ? null : $env['DB_SSL_CA'];
        $sslMode = $env['DB_SSLMODE'] ?? '';
        Tls::check($sslMode, $sslCa, Tls::isLocal($host));
        $sslCa = match ($sslMode) {
            '' => $sslCa,
            'verify' => $sslCa ?? throw InvalidConfiguration::missingVariable('DB_SSL_CA'),
            'disable' => null,
            default => throw InvalidConfiguration::invalidVariable('DB_SSLMODE', 'must be one of disable, verify'),
        };

        return new self(
            $env['DB_DATABASE'],
            $env['DB_USERNAME'],
            $env['DB_PASSWORD'],
            $host,
            $port,
            $charset,
            sslCa: $sslCa,
        );
    }

    #[Override]
    public function connect(): PDO
    {
        return new PDO($this->dsn, $this->username, (string) $this->password->getValue(), $this->attributes);
    }

    /**
     * @return array<int, mixed>
     */
    private function tls(): array
    {
        if ($this->sslCa === null) {
            return [];
        }

        // Two steps: Mago's stubs give both constants the same value, and would report a duplicate key.
        $tls = [PdoMysql::ATTR_SSL_CA => $this->sslCa];
        $tls[PdoMysql::ATTR_SSL_VERIFY_SERVER_CERT] = true;

        return $tls;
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
    public function isParameterMismatch(PDOException $e): bool
    {
        return false; // MySQL reports it as the standard HY093, which Database already recognises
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

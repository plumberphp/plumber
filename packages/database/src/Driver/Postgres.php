<?php

declare(strict_types=1);

namespace Plumber\Database\Driver;

use InvalidArgumentException;
use Override;
use PDO;
use PDOException;
use Plumber\Database\Contract\ResettableDriverInterface;
use Plumber\Database\Database;
use Plumber\Database\Enum\SslMode;
use Plumber\Database\Error\InvalidSetting;
use Plumber\Database\Error\MissingSetting;
use Plumber\Database\Internal\SqlState;
use Plumber\Result\Result;

use function Plumber\Result\err;
use function Plumber\Result\ok;

/**
 * PostgreSQL, through pdo_pgsql. lastInsertId() needs no sequence name: it returns LASTVAL(). The password is kept
 * in a SensitiveParameterValue, so dumping, logging or serializing the driver never shows it.
 */
final class Postgres implements ResettableDriverInterface
{
    // libpq's connect_timeout in seconds, unless $options sets PDO::ATTR_TIMEOUT: without one libpq waits forever.
    private const int CONNECT_TIMEOUT = 10;

    // admin_shutdown (pg_terminate_backend), crash_shutdown, cannot_connect_now (starting up or shutting down),
    // idle_session_timeout
    private const array CONNECTION_LOST = ['57P01', '57P02', '57P03', '57P05'];

    // PGRES_FATAL_ERROR: with SQLSTATE HY000, libpq failed on its side ("server closed the connection
    // unexpectedly", "no connection to the server") and no server error came back.
    private const int CLIENT_FAILURE = 7;

    // The protocol-violation message a parameter/placeholder mismatch carries, apart from other 08P01 errors.
    private const string BIND_MESSAGE_MISMATCH = 'bind message supplies';

    // Each would add a connection parameter of its own: pdo_pgsql turns ";" into a space for libpq, which splits
    // parameters on whitespace and reads quotes and backslashes as escapes. libpq reads the DSN as a C string, so a NUL
    // would cut off the rest: the sslmode and sslrootcert that follow the host and database.
    private const string UNSAFE = '/[;\s\'\\\\\x00]/';

    private const string UNSAFE_REASON = 'must not contain ";", whitespace, quotes, backslashes or NUL bytes';

    public string $dsn {
        get => "pgsql:host={$this->host};port={$this->port};dbname={$this->database}"
            . ($this->sslMode === null ? '' : ";sslmode={$this->sslMode->value}")
            . ($this->sslRootCert === null ? '' : ";sslrootcert={$this->sslRootCert}");
    }

    /**
     * The PDO attributes connect() passes: $options over the connect timeout and Database::PDO_DEFAULTS.
     *
     * @var array<int, mixed>
     */
    public array $attributes {
        get => $this->options + [PDO::ATTR_TIMEOUT => self::CONNECT_TIMEOUT] + Database::PDO_DEFAULTS;
    }

    /** What the DSN asks libpq for: the given mode, else VerifyFull when there is a CA bundle, else null. */
    public readonly ?SslMode $sslMode;

    private \SensitiveParameterValue $password;

    /**
     * @param array<int, mixed> $options PDO attributes, merged over a 10-second connect timeout (PDO::ATTR_TIMEOUT,
     * libpq's connect_timeout) and Database::PDO_DEFAULTS
     * @param ?SslMode $sslMode without a $sslRootCert, null leaves it to libpq: PGSSLMODE, else `prefer` (TLS when
     * offered, unverified). With one, null means VerifyFull: libpq reads the CA bundle only for verify-ca and
     * verify-full, so a bundle that went unread would look like verification and give none. A mode of your own
     * (even `prefer`) is kept.
     * @param ?string $sslRootCert path to the CA bundle that signed the server's certificate; null leaves it to
     * libpq: PGSSLROOTCERT, else ~/.postgresql/root.crt
     *
     * @throws InvalidArgumentException when $host, $database or $sslRootCert holds a ";", whitespace, a quote or a
     * backslash, which would add a connection parameter of its own (pdo_pgsql turns ";" into a space for libpq), or a
     * NUL byte, which would cut the DSN short and drop the sslmode and sslrootcert after it
     */
    public function __construct(
        public readonly string $database,
        public readonly string $username,
        #[\SensitiveParameter]
        string $password,
        public readonly string $host = 'localhost',
        public readonly int $port = 5_432,
        public readonly array $options = [],
        ?SslMode $sslMode = null,
        public readonly ?string $sslRootCert = null,
    ) {
        $this->password = new \SensitiveParameterValue($password);
        $this->sslMode = $sslMode ?? ($sslRootCert === null ? null : SslMode::VerifyFull);
        $unsafe = self::firstUnsafe(['host' => $host, 'database' => $database, 'sslRootCert' => $sslRootCert ?? '']);
        if ($unsafe !== null) {
            throw new InvalidArgumentException("{$unsafe} " . self::UNSAFE_REASON . '.');
        }
    }

    /**
     * Reads DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD, DB_SSLMODE (libpq's sslmode) and DB_SSL_CA
     * (the CA bundle, libpq's sslrootcert). An empty password is allowed; a missing one isn't. An unset or empty
     * DB_SSLMODE or DB_SSL_CA leaves it to libpq; a DB_SSL_CA without a DB_SSLMODE verifies (verify-full), like
     * MySql.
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
        $sslRootCert = ($env['DB_SSL_CA'] ?? '') === '' ? null : $env['DB_SSL_CA'];
        $unsafe = self::firstUnsafe([
            'DB_HOST' => $host,
            'DB_DATABASE' => $env['DB_DATABASE'],
            'DB_SSL_CA' => $sslRootCert ?? '',
        ]);
        if ($unsafe !== null) {
            return err(new InvalidSetting($unsafe, self::UNSAFE_REASON));
        }

        $port = filter_var($env['DB_PORT'] ?? '5432', FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65_535],
        ]);
        if ($port === false) {
            return err(new InvalidSetting('DB_PORT', 'must be a port number, 1 to 65535'));
        }

        $rawSslMode = $env['DB_SSLMODE'] ?? '';
        $sslMode = $rawSslMode === '' ? null : SslMode::tryFrom($rawSslMode);
        if ($rawSslMode !== '' && $sslMode === null) {
            return err(
                new InvalidSetting(
                    'DB_SSLMODE',
                    'must be one of ' . implode(', ', array_column(SslMode::cases(), 'value')),
                ),
            );
        }

        return ok(
            new self(
                $env['DB_DATABASE'],
                $env['DB_USERNAME'],
                $env['DB_PASSWORD'],
                $host,
                $port,
                sslMode: $sslMode,
                sslRootCert: $sslRootCert,
            ),
        );
    }

    #[Override]
    public function connect(): PDO
    {
        return new PDO($this->dsn, $this->username, (string) $this->password->getValue(), $this->attributes);
    }

    #[Override]
    public function isConnectionLost(PDOException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());

        return (
            $sqlState === SqlState::GENERAL_ERROR
            && ($e->errorInfo[1] ?? null) === self::CLIENT_FAILURE
            || str_starts_with($sqlState, '08') // SQLSTATE class 08: connection exception
            || in_array($sqlState, self::CONNECTION_LOST, strict: true)
        );
    }

    #[Override]
    public function isParameterMismatch(PDOException $e): bool
    {
        // getCode() is the SQLSTATE. A protocol violation is any kind: only the message (server's language) tells
        // this one apart.
        return $e->getCode() === SqlState::PROTOCOL_VIOLATION
        && str_contains($e->getMessage(), self::BIND_MESSAGE_MISMATCH);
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
     * One round trip: RESET SESSION AUTHORIZATION (also the role: RESET ALL leaves both), RESET ALL (search_path,
     * time zone, lc_messages and every other SET, custom settings too), the session's advisory locks, LISTEN and open
     * cursors. Not reset: temporary tables and sequences, and the prepared statements (Database keeps using
     * them). DISCARD ALL would reset those too, and drop the statements Database caches.
     */
    #[Override]
    public function reset(PDO $pdo): void
    {
        $pdo->exec('RESET SESSION AUTHORIZATION; RESET ALL; SELECT pg_advisory_unlock_all(); UNLISTEN *; CLOSE ALL');
    }

    /**
     * @param array<string, string> $values
     *
     * @return string|null the name of the first value with an UNSAFE character
     */
    private static function firstUnsafe(array $values): ?string
    {
        return array_find_key($values, static fn(string $value): bool => preg_match(self::UNSAFE, $value) === 1);
    }
}

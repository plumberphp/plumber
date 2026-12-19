<?php

declare(strict_types=1);

namespace Plumber\Database\Driver;

use Override;
use PDO;
use PDOException;
use Plumber\Database\Contract\DriverInterface;
use Plumber\Database\Database;
use Plumber\Database\Exception\InvalidConfiguration;
use Plumber\Database\Internal\SqlState;
use RuntimeException;
use WeakMap;

/**
 * SQLite, through pdo_sqlite: a file, or a private in-memory database (the default) for tests and scripts. Foreign
 * keys are enforced (SQLite leaves them off), so a broken reference is a ConstraintViolation like on a server.
 */
final readonly class Sqlite implements DriverInterface
{
    /**
     * Lock files held per connection: dropping the connection closes them, which releases the locks.
     *
     * @var WeakMap<PDO, array<string, resource>>
     */
    private WeakMap $locks;

    /**
     * @param array<int, mixed> $options PDO attributes, merged over Database::PDO_DEFAULTS; PDO::ATTR_TIMEOUT is how
     * long a statement waits for another connection's write. Not in a transaction that read first: its first write
     * fails at once with SQLITE_BUSY (errorInfo[1] 5), since waiting could deadlock; begin with the write, or retry
     */
    public function __construct(
        public string $path = ':memory:',
        public array $options = [],
    ) {
        $this->locks = new WeakMap();
    }

    /**
     * Reads DB_PATH, the database file. It is required: an app that configures itself from the environment wants
     * its data kept, and a missing setting falling back to `:memory:` would lose it on every restart. Pass
     * `:memory:` to ask for it.
     *
     * @param array<string, string>|null $env defaults to getenv()
     *
     * @throws InvalidConfiguration when DB_PATH is missing or empty
     */
    public static function fromEnvironment(?array $env = null): self
    {
        $env ??= getenv();
        $path = $env['DB_PATH'] ?? '';

        return $path === '' ? throw InvalidConfiguration::missingVariable('DB_PATH') : new self($path);
    }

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

    #[Override]
    public function isParameterMismatch(PDOException $e): bool
    {
        // SQLite surfaces it server-side as SQLITE_RANGE under the HY000 class.
        return (
            ($e->errorInfo[0] ?? null) === SqlState::GENERAL_ERROR
            && ($e->errorInfo[1] ?? null) === SqlState::SQLITE_RANGE
        );
    }

    /**
     * SQLite has no named locks: an flock() on a file in a private per-user directory, keyed by the database path
     * and $name. Every ':memory:' database shares one key space.
     *
     * @throws RuntimeException when the lock file can't be opened
     */
    #[Override]
    public function tryLock(PDO $pdo, string $name): bool
    {
        $database = realpath($this->path);
        $database = $database === false ? $this->path : $database;
        $path = $this->lockDirectory() . '/' . sha1("{$database}\0{$name}") . '.lock';
        $file = fopen($path, mode: 'c');
        if ($file === false) {
            throw new RuntimeException("Can't open the lock file {$path}.");
        }

        if (!flock($file, LOCK_EX | LOCK_NB)) {
            return false;
        }

        // ArrayAccess can't write a nested key in place.
        $held = $this->locks[$pdo] ?? [];
        $held[$name] = $file;
        $this->locks[$pdo] = $held;

        return true;
    }

    #[Override]
    public function unlock(PDO $pdo, string $name): void
    {
        $held = $this->locks[$pdo] ?? [];
        $file = $held[$name] ?? null;
        if ($file !== null) {
            fclose($file); // releases the flock
            unset($held[$name]);
            $this->locks[$pdo] = $held;
        }
    }

    /**
     * A private `0700` directory for the lock files, one per user. The temp directory is world-writable on a
     * shared host, where another user could pre-create or symlink a predictable lock path and so hijack or hold
     * the lock; a directory only this user can enter closes that off.
     *
     * @throws RuntimeException when the directory is not a directory this user owns privately
     */
    private function lockDirectory(): string
    {
        $uid = function_exists('posix_geteuid') ? posix_geteuid() : (int) getmyuid(); // the process user, not the script owner
        $directory = sys_get_temp_dir() . '/plumber-sqlite-locks-' . $uid;
        // A concurrent worker may create it first; the lstat below is the real check either way.
        if (!is_dir($directory) && !mkdir($directory, 0o700) && !is_dir($directory)) {
            throw new RuntimeException("Can't create the SQLite lock directory {$directory}.");
        }

        $stat = lstat($directory);
        if (
            $stat === false
            || ($stat['mode'] & 0o170000) !== 0o040000 // a real directory, not a symlink or file
            || $stat['uid'] !== $uid
            || ($stat['mode'] & 0o077) !== 0 // no group or other access
        ) {
            throw new RuntimeException("The SQLite lock directory {$directory} is not private to this user.");
        }

        return $directory;
    }
}

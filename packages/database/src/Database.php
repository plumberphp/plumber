<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Database;

use InvalidArgumentException;
use LogicException;
use NandorDudas\Plumber\Database\Contract\DatabaseInterface;
use NandorDudas\Plumber\Database\Contract\DriverInterface;
use NandorDudas\Plumber\Database\Contract\RowsInterface;
use NandorDudas\Plumber\Database\Error\ConstraintViolation;
use NandorDudas\Plumber\Database\Error\LockNotAcquired;
use NandorDudas\Plumber\Database\Error\RowNotFound;
use NandorDudas\Result\Result;
use PDO;
use PDOException;
use PDOStatement;

use function NandorDudas\Result\err;
use function NandorDudas\Result\ok;

/**
 * Connects lazily, on the first query, through any driver: MySql, Postgres, Sqlite, or your own DriverInterface.
 */
final class Database implements DatabaseInterface
{
    /** Drivers merge their options over these: native prepares, typed fetches. */
    public const array PDO_DEFAULTS = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_STRINGIFY_FETCHES => false,
    ];

    private const int LOCK_POLL_MICROSECONDS = 50_000;

    private ?PDO $pdo = null;

    /** @var array<string, true> names of the locks lock() holds */
    private array $locks = [];

    #[\Override]
    public bool $isConnected {
        get => $this->pdo !== null;
    }

    public function __construct(
        private readonly DriverInterface $driver,
    ) {}

    #[\Override]
    public function connect(): void
    {
        if ($this->pdo === null) {
            $pdo = $this->driver->connect();
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); // everything below relies on it
            $this->pdo = $pdo;
        }
    }

    #[\Override]
    public function disconnect(): void
    {
        if ($this->pdo?->inTransaction() === true) {
            $this->pdo->rollBack();
        }

        $this->pdo = null;
    }

    #[\Override]
    #[\NoDiscard('a constraint violation would go unnoticed')]
    public function execute(string $sql, array $params = []): Result
    {
        try {
            return ok($this->run($sql, $params)->rowCount());
        } catch (PDOException $e) {
            $violation = ConstraintViolation::from($e);

            return $violation === null ? throw $e : err($violation);
        }
    }

    #[\Override]
    #[\NoDiscard]
    public function query(string $sql, array $params = []): RowsInterface
    {
        return new Rows($this->run($sql, $params));
    }

    #[\Override]
    #[\NoDiscard]
    public function fetchOne(string $sql, array $params = []): Result
    {
        $rows = $this->query($sql, $params);
        $row = $rows->next();
        $rows->close();

        return $row === null ? err(new RowNotFound($sql, $params)) : ok($row);
    }

    #[\Override]
    #[\NoDiscard]
    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->query($sql, $params)->all();
    }

    #[\Override]
    #[\NoDiscard]
    public function lastInsertId(?string $sequence = null): string
    {
        $id = $this->pdo()->lastInsertId($sequence);

        return $id === false ? throw new LogicException('The driver reported no insert ID.') : $id;
    }

    #[\Override]
    #[\NoDiscard('an Err rolled the transaction back')]
    public function transaction(callable $work): Result
    {
        $pdo = $this->pdo();
        if ($pdo->inTransaction()) {
            throw new LogicException('Transactions cannot be nested.');
        }

        $this->reconnecting(fn(): bool => $this->pdo()->beginTransaction());
        $pdo = $this->pdo();
        $committed = false;
        try {
            $result = $work($this);
            if ($result->isOk()) {
                $pdo->commit();
                $committed = true;
            }

            return $result;
        } finally {
            // The work may have ended the transaction itself (MySQL commits implicitly on DDL).
            if (!$committed && $this->pdo?->inTransaction() === true) {
                try {
                    $pdo->rollBack();
                } catch (PDOException) {
                    // The connection died with the transaction: nothing left to roll back, and the exception the
                    // work threw (if any) is the one worth seeing. Reconnect on the next query.
                    $this->pdo = null;
                }
            }
        }
    }

    #[\Override]
    #[\NoDiscard('an Err means the work never ran')]
    public function lock(string $name, callable $work, int $timeout = 0): Result
    {
        if ($timeout < 0) {
            throw new InvalidArgumentException('The lock timeout must not be negative.');
        }

        if (array_key_exists($name, $this->locks)) {
            throw new LogicException("The lock {$name} is already held.");
        }

        $deadline = hrtime(true) + ($timeout * 1_000_000_000);
        while (!$this->reconnecting(fn(): bool => $this->driver->tryLock($this->pdo(), $name))) {
            if (hrtime(true) >= $deadline) {
                return err(new LockNotAcquired($name, $timeout));
            }

            usleep(self::LOCK_POLL_MICROSECONDS);
        }

        $pdo = $this->pdo();
        $this->locks[$name] = true;
        try {
            return $work($this);
        } finally {
            unset($this->locks[$name]);
            // A new connection means the lock died with the old one.
            if ($this->pdo === $pdo) {
                try {
                    $this->driver->unlock($pdo, $name);
                } catch (PDOException) {
                    // Dropping the connection releases the lock, and keeps the work's own exception (if any).
                    $this->pdo = null;
                }
            }
        }
    }

    private function pdo(): PDO
    {
        $this->connect();

        return $this->pdo ?? throw new LogicException('Not connected.');
    }

    /**
     * Only the prepare is retried on a fresh connection: a server-side prepare (the default, no emulation) is the
     * first round trip on a dropped connection, and a statement that failed to prepare never ran. A statement that
     * fails to execute may have run before the connection died, so it is not sent again; the connection is still
     * dropped, and the next query reconnects.
     *
     * @param array<array-key, mixed> $params validated by Parameters::execute()
     *
     * @throws InvalidArgumentException when the parameters can't be bound as given
     */
    private function run(string $sql, array $params): PDOStatement
    {
        $statement = $this->reconnecting(function () use ($sql): PDOStatement {
            $statement = $this->pdo()->prepare($sql);

            // false only without ERRMODE_EXCEPTION
            return $statement === false ? throw new LogicException("Can't prepare: {$sql}") : $statement;
        });

        try {
            Parameters::execute($statement, $sql, $params);
        } catch (PDOException $e) {
            $this->forgetLostConnection($e);

            throw $e;
        }

        return $statement;
    }

    /**
     * Runs $work, and once more on a fresh connection if the server had dropped the old one: a long-lived process
     * (a worker) otherwise fails every query after the server's idle timeout or a restart. $work must be safe to
     * repeat. Never inside a transaction or while holding a lock: they died with the connection, and the work must
     * not go on without them.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    private function reconnecting(\Closure $work): mixed
    {
        try {
            return $work();
        } catch (PDOException $e) {
            $pinned = $this->pdo?->inTransaction() === true || $this->locks !== [];
            if (!$this->forgetLostConnection($e) || $pinned) {
                throw $e;
            }

            return $work();
        }
    }

    /**
     * Drops the connection when $e says it is gone, so it is not reused: a worker would otherwise fail every query
     * until it restarts.
     *
     * @return bool whether the connection was lost
     */
    private function forgetLostConnection(PDOException $e): bool
    {
        $lost = $this->driver->isConnectionLost($e);
        if ($lost) {
            $this->pdo = null;
        }

        return $lost;
    }
}

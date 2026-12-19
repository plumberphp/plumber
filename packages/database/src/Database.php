<?php

declare(strict_types=1);

namespace Plumber\Database;

use InvalidArgumentException;
use LogicException;
use PDO;
use PDOException;
use PDOStatement;
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Contract\DriverInterface;
use Plumber\Database\Contract\ResettableDriverInterface;
use Plumber\Database\Contract\RowsInterface;
use Plumber\Database\Error\ConstraintViolation;
use Plumber\Database\Error\LockNotAcquired;
use Plumber\Database\Error\RowNotFound;
use Plumber\Database\Internal\Parameters;
use Plumber\Database\Internal\Prepared;
use Plumber\Database\Internal\Rows;
use Plumber\Database\Internal\SqlState;
use Plumber\Database\Internal\Statements;
use Plumber\Result\Result;

use function Plumber\Result\err;
use function Plumber\Result\ok;

/**
 * Connects lazily, on the first query, through any driver: MySql, Postgres, Sqlite, or your own DriverInterface.
 */
// One facade over query, transaction, savepoint, lock and retry paths: splitting it would only move the branches.
// @mago-expect lint:cyclomatic-complexity
// @mago-expect lint:too-many-methods
// @mago-expect lint:kan-defect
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

    private readonly Statements $statements;

    /** @var array<string, true> names of the locks lock() holds */
    private array $locks = [];

    /**
     * Whether transaction() is running its work. Not PDO::inTransaction(): pdo_pgsql reports a dead connection as
     * inside a transaction, which would keep it from being dropped and replaced.
     */
    private bool $transacting = false;

    /**
     * A failed unlock or rollback left the connection in doubt: drop it, but only once no transaction or lock runs
     * on it, since a new connection would let their work go on without them (dropping it then also releases a
     * session lock the failed unlock left held).
     */
    private bool $dropConnection = false;

    /** Whether transaction() or lock() runs work on the connection: it must not be replaced until they end. */
    private bool $pinned {
        get => $this->transacting || $this->locks !== [];
    }

    /** Statements that failed so far: transaction() compares it before its COMMIT, to know one failed in the work. */
    private int $failedStatements = 0;

    #[\Override]
    public bool $isConnected {
        get => $this->pdo !== null;
    }

    public function __construct(
        private readonly DriverInterface $driver,
    ) {
        $this->statements = new Statements();
    }

    #[\Override]
    public function connect(): void
    {
        $this->pdo();
    }

    #[\Override]
    public function disconnect(): void
    {
        if ($this->pinned) {
            throw new LogicException(
                "Can't disconnect inside a transaction or a lock: the rest of the work would run outside the"
                . ' transaction or without the lock.',
            );
        }

        $pdo = $this->pdo;
        $this->forgetConnection();
        if ($pdo?->inTransaction() === true) {
            try {
                $pdo->rollBack();
            } catch (PDOException) { // @mago-expect lint:no-empty-catch-clause
                // The server rolls back what the closed connection left open.
            }
        }
    }

    #[\Override]
    public function reset(): void
    {
        if ($this->pinned) {
            throw new LogicException(
                "Can't reset inside a transaction or a lock: it would end the transaction, or release the lock.",
            );
        }

        $pdo = $this->pdo;
        if ($pdo === null) {
            return;
        }

        try {
            if ($pdo->inTransaction()) {
                $pdo->rollBack(); // a raw BEGIN of the app: transaction() leaves none open
            }

            if ($this->driver instanceof ResettableDriverInterface) {
                $this->driver->reset($pdo);
            }
        } catch (PDOException) {
            // A dead connection or a failed reset: either way a new connection is a clean session.
            $this->forgetConnection();
        }
    }

    #[\Override]
    #[\NoDiscard('a constraint violation would go unnoticed')]
    public function execute(string $sql, array $params = []): Result
    {
        try {
            $prepared = $this->run($sql, $params);
            $count = $prepared->statement->rowCount();
            $this->counted($prepared->release(...));

            return ok($count);
        } catch (PDOException $e) {
            $violation = ConstraintViolation::from($e);

            return $violation === null ? throw $e : err($violation);
        }
    }

    #[\Override]
    #[\NoDiscard]
    public function query(string $sql, array $params = []): RowsInterface
    {
        $prepared = $this->run($sql, $params);

        return new Rows($prepared->statement, $prepared, fn(): int => ++$this->failedStatements);
    }

    #[\Override]
    #[\NoDiscard]
    public function fetchOne(string $sql, array $params = []): Result
    {
        // Only execute() returns a violation, as documented: a failed query or fetch throws, counted on its way.
        $rows = $this->query($sql, $params);

        try {
            $row = $rows->next();
        } finally {
            $rows->close();
        }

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
    public function lastInsertId(?string $sequence = null): int
    {
        // A sequence name makes pdo_pgsql run currval(), which fails (and aborts a transaction) before any nextval().
        $id = $this->counted($this->pdo()->lastInsertId(...), $sequence);
        $generated = $id === false ? false : filter_var($id, FILTER_VALIDATE_INT);

        return is_int($generated) && $generated > 0
            ? $generated
            : throw new LogicException(sprintf(
                'No generated id to read (the driver reported %s): read it right after an INSERT that affected a row,'
                . ' or use INSERT ... RETURNING.',
                $id === false ? 'none' : "\"{$id}\"",
            ));
    }

    #[\Override]
    public function script(string $sql): void
    {
        try {
            $this->pdo()->exec($sql);
        } catch (PDOException $e) {
            // Not reconnecting(): the script may have run in part, and running it again would repeat what it applied.
            ++$this->failedStatements;
            $this->forgetLostConnection($e);

            throw $e;
        }
    }

    #[\Override]
    #[\NoDiscard('an Err rolled the transaction back')]
    public function transaction(callable $work): Result
    {
        if ($this->transacting) {
            throw new LogicException('Transactions cannot be nested.');
        }

        $this->reconnecting(fn(): bool => $this->pdo()->beginTransaction());
        $pdo = $this->pdo();
        $this->transacting = true;
        $failedBefore = $this->failedStatements;
        try {
            return $this->commitOk($work($this), $pdo, $failedBefore);
        } finally {
            $this->transacting = false;
            // Nothing is left open after a commit, or when the work ended the transaction itself (MySQL commits
            // implicitly on DDL): only a failed COMMIT, an Err or a throw leaves one to roll back.
            if ($this->pdo?->inTransaction() === true) {
                try {
                    $pdo->rollBack();
                } catch (PDOException) {
                    // The connection died with the transaction: nothing left to roll back, and the exception the
                    // work threw (if any) is the one worth seeing. Reconnect on the next query.
                    $this->dropConnection = true;
                }
            }

            $this->dropWhenUnpinned();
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
        while (!$this->reconnecting(fn(): bool => $this->counted($this->driver->tryLock(...), $this->pdo(), $name))) {
            $remaining = $deadline - hrtime(true);
            if ($remaining <= 0) {
                return err(new LockNotAcquired($name, $timeout));
            }

            // Don't overshoot a short timeout: sleep the poll interval, or the time left (ns -> us) if that is less.
            usleep(max(0, (int) min(self::LOCK_POLL_MICROSECONDS, $remaining / 1_000)));
        }

        $pdo = $this->pdo();
        $this->locks[$name] = true;
        try {
            return $work($this);
        } finally {
            unset($this->locks[$name]);
            // The connection can't change while a lock is held: nothing drops it then, and disconnect() refuses.
            try {
                $this->counted($this->driver->unlock(...), $pdo, $name);
            } catch (PDOException) {
                // Dropping the connection releases the lock, and keeps the work's own exception (if any).
                $this->dropConnection = true;
            }

            $this->dropWhenUnpinned();
        }
    }

    /**
     * Commits on an Ok. The parameter type is the check that the work returned a Result: a block closure that forgets
     * its `return` fails here, naming Result, as lock() does, and not as a call on null.
     *
     * PostgreSQL aborts a transaction when a statement fails (a constraint violation too), and turns its COMMIT into a
     * ROLLBACK without an error: an Ok whose work recovered from that failure would report data that was not stored.
     * After a failed statement, one more statement tells the two apart: it throws SQLSTATE 25P02 in an aborted
     * transaction, and runs in any other (MySQL, SQLite, or PostgreSQL after a rollback to a savepoint).
     *
     * @template T
     * @template E
     *
     * @param Result<T, E> $result
     * @param int $failedBefore $failedStatements when the work began
     *
     * @return Result<T, E>
     *
     * @throws PDOException when the COMMIT fails, or the work recovered from a failed statement that aborted the
     * transaction
     */
    private function commitOk(Result $result, PDO $pdo, int $failedBefore): Result
    {
        return $result->inspect(function () use ($pdo, $failedBefore): void {
            if ($this->failedStatements !== $failedBefore) {
                $pdo->query('SELECT 1');
            }

            // DDL on MySQL commits implicitly: the work may have ended the transaction itself.
            if ($pdo->inTransaction()) {
                $pdo->commit();
            }
        });
    }

    /**
     * Runs a statement that is not a run(), and counts it when it fails: PostgreSQL aborts the open transaction on
     * any failed statement, a lock, an unlock or a currval() too.
     *
     * @template T
     *
     * @param \Closure(mixed...): T $statement
     *
     * @return T
     */
    private function counted(\Closure $statement, mixed ...$args): mixed
    {
        try {
            return $statement(...$args);
        } catch (PDOException $e) {
            ++$this->failedStatements;

            throw $e;
        }
    }

    private function dropWhenUnpinned(): void
    {
        if ($this->dropConnection && !$this->pinned) {
            $this->dropConnection = false;
            $this->forgetConnection();
        }
    }

    private function forgetConnection(): void
    {
        $this->pdo = null;
        $this->statements->clear(); // its statements keep the connection open
    }

    private function pdo(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }

        $pdo = $this->driver->connect();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); // everything below relies on it

        return $this->pdo = $pdo;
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
    private function run(string $sql, array $params): Prepared
    {
        try {
            $normalized = Parameters::normalize($params);
            $shape = array_keys($normalized);

            return $this->reuse($sql, $normalized, $shape) ?? $this->prepareAndExecute($sql, $normalized, $shape);
        } catch (PDOException|InvalidArgumentException $e) {
            // A failed prepare or a bad bind aborts a PostgreSQL transaction too.
            ++$this->failedStatements;

            if ($e instanceof PDOException) {
                $this->forgetLostConnection($e);
            }

            throw $e;
        }
    }

    /**
     * Runs the statement kept for $sql, if there is one that is free. A statement that fails is dropped, and when
     * PostgreSQL says a schema change outdated its plan (a migration under a running worker) it is prepared anew,
     * unless a transaction is open: the error aborted it.
     *
     * @param array<int|non-empty-string, mixed> $normalized
     * @param list<int|string> $shape
     */
    private function reuse(string $sql, array $normalized, array $shape): ?Prepared
    {
        $pdo = $this->pdo;
        if ($pdo === null) {
            return null;
        }

        $prepared = $this->statements->take($pdo, $sql, $shape, $pdo->inTransaction());
        if ($prepared === null) {
            return null;
        }

        try {
            Parameters::execute($this->driver, $prepared->statement, $sql, $normalized);

            return $prepared;
        } catch (PDOException $e) {
            $this->statements->evict($sql, $prepared);
            $replanned = ($e->errorInfo[0] ?? null) === SqlState::FEATURE_NOT_SUPPORTED && !$pdo->inTransaction();

            return $replanned ? null : throw $e;
        } catch (InvalidArgumentException $e) {
            $this->statements->evict($sql, $prepared);

            throw $e;
        }
    }

    /**
     * @param array<int|non-empty-string, mixed> $normalized
     * @param list<int|string> $shape
     */
    private function prepareAndExecute(string $sql, array $normalized, array $shape): Prepared
    {
        $statement = $this->reconnecting(function () use ($sql): PDOStatement {
            $statement = $this->pdo()->prepare($sql);

            // false only without ERRMODE_EXCEPTION
            return $statement === false ? throw new LogicException("Can't prepare: {$sql}") : $statement;
        });

        Parameters::execute($this->driver, $statement, $sql, $normalized);
        $prepared = new Prepared($statement, $shape, $statement->columnCount() > 0);
        $this->statements->keep($this->pdo(), $sql, $prepared);

        return $prepared;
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
            if (!$this->forgetLostConnection($e)) {
                throw $e;
            }

            return $work();
        }
    }

    /**
     * Drops the connection when $e says it is gone, so it is not reused: a worker would otherwise fail every query
     * until it restarts. Not inside transaction() or while holding a lock: they died with the connection, and a new
     * one would let the work go on without them. The dead connection stays, so every later query of the work fails
     * too, and is dropped when the transaction or the lock ends.
     *
     * @return bool whether the connection was dropped
     */
    private function forgetLostConnection(PDOException $e): bool
    {
        if ($this->pinned || !$this->driver->isConnectionLost($e)) {
            return false;
        }

        $this->forgetConnection();

        return true;
    }
}

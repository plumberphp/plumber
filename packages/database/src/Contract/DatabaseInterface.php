<?php

declare(strict_types=1);

namespace Plumber\Database\Contract;

use InvalidArgumentException;
use LogicException;
use PDOException;
use Plumber\Database\Error\ConstraintViolation;
use Plumber\Database\Error\LockNotAcquired;
use Plumber\Database\Error\RowNotFound;
use Plumber\Database\ValueObject\Row;
use Plumber\Result\Result;
use TypeError;

/**
 * Parameters (`Params`) are a list for `?` placeholders, `[$id, $email]`, or keyed by name for `:name` ones,
 * `['id' => $id, 'email' => $email]` (the colon is optional). Each value is bound with its type: int, float (as
 * a string), string, bool, a backed enum (its value) or null. Parameters that could bind the wrong value throw
 * InvalidArgumentException before anything is sent: mixed list and named keys, an invalid name, a name given
 * twice, a value of another type, a name the statement doesn't have, or (MySQL, PostgreSQL) a placeholder left
 * without a value. SQLite binds a placeholder left without a value as NULL.
 *
 * @psalm-type Value = int|float|string|bool|\BackedEnum|null
 * @psalm-type Params = list<Value>|array<non-empty-string, Value>
 */
interface DatabaseInterface extends ConnectionInterface
{
    /**
     * Runs a write. A constraint violation is an Err; any other SQL error throws. The affected rows of an UPDATE are
     * the ones it matched, changed or not, on every driver (MySQL's default counts only the changed ones: MySql asks
     * for matched).
     *
     * @throws InvalidArgumentException when the parameters can't be bound as given
     *
     * @param Params $params
     *
     * @return Result<int, ConstraintViolation> the number of affected rows
     */
    #[\NoDiscard('a constraint violation would go unnoticed')]
    public function execute(string $sql, array $params = []): Result;

    /**
     * @param Params $params
     */
    #[\NoDiscard]
    public function query(string $sql, array $params = []): RowsInterface;

    /**
     * @param Params $params
     *
     * @return Result<Row, RowNotFound>
     */
    #[\NoDiscard]
    public function fetchOne(string $sql, array $params = []): Result;

    /**
     * @param Params $params
     *
     * @return list<Row>
     */
    #[\NoDiscard]
    public function fetchAll(string $sql, array $params = []): array;

    /**
     * The id this connection's last INSERT generated: read it right after an INSERT that affected a row. One that
     * inserted nothing (INSERT IGNORE, ON CONFLICT DO NOTHING) leaves an id it didn't insert: an earlier one, none or
     * a skipped sequence value. Check the affected rows first, or use INSERT ... RETURNING.
     *
     * @return positive-int
     *
     * @throws LogicException when there is no generated id to read: none yet on this connection ("0"), or one that
     * is not an integer PHP can hold (a BIGINT UNSIGNED above PHP_INT_MAX: read it with INSERT ... RETURNING).
     */
    #[\NoDiscard]
    public function lastInsertId(?string $sequence = null): int;

    /**
     * Runs SQL that holds several statements, as written: unprepared, with no parameters and no result. For schema
     * scripts and migrations, never for request data: nothing is bound, so a value in $sql is SQL. A failing
     * statement throws and ends the script; MySQL and SQLite keep the statements before it, PostgreSQL rolls the
     * whole script back (it runs as one transaction, unless it has its own BEGIN and COMMIT). A lost connection is
     * dropped but not retried, since the script may have run in part: the next call connects anew.
     *
     * @throws PDOException when a statement fails.
     */
    public function script(string $sql): void;

    /**
     * Runs `$work` in a transaction. Only an Ok commits; an Err rolls back. An exception
     * rolls back and propagates unchanged. A lost connection is not replaced while the work runs: every query
     * after it fails too, instead of running outside the transaction. A failing COMMIT (a deferred constraint, a
     * dead connection) throws its PDOException, never an Err: the transaction is rolled back first, or the
     * connection dropped when that fails too.
     *
     * PostgreSQL aborts the transaction when a statement fails (a ConstraintViolation too): it can only be rolled
     * back, and a COMMIT does that without an error. Return the Err to roll back; don't recover from it with
     * catch() or ok() to carry on. If the work does, this throws the PDOException (SQLSTATE 25P02) instead of
     * returning an Ok for data that was not stored. To carry on after a statement that may fail, avoid the failure
     * (ON CONFLICT DO NOTHING) or wrap it in SAVEPOINT / ROLLBACK TO SAVEPOINT. MySQL and SQLite only undo the
     * failed statement.
     *
     * @template T
     * @template E
     *
     * @param callable(DatabaseInterface): Result<T, E> $work
     *
     * @return Result<T, E>
     *
     * @throws LogicException when a transaction is already open, or the work calls disconnect().
     * @throws TypeError when the work returns anything but a Result (a closure that forgets its `return`).
     * @throws PDOException when the COMMIT fails, or the work recovered from a statement that aborted the
     * transaction (PostgreSQL).
     */
    #[\NoDiscard('an Err rolled the transaction back')]
    public function transaction(callable $work): Result;

    /**
     * Runs `$work` holding a named advisory lock: a mutex across processes, e.g. so a scheduled job runs once. Waits
     * up to `$timeout` seconds (0: tries once) for another connection to release it. The lock is released when the
     * work returns or throws, and ends with the connection: a lost connection is never silently replaced while a
     * lock is held, the query throws instead.
     *
     * `$timeout` is the only wait: innodb_lock_wait_timeout and lock_timeout govern the row and table locks the
     * work takes, not this one. A connection the server closes for idling (MySQL wait_timeout, Postgres
     * idle_session_timeout) releases the lock while the work goes on: keep long work below that timeout.
     *
     * @template T
     * @template E
     *
     * @param callable(DatabaseInterface): Result<T, E> $work
     *
     * @return Result<T, E|LockNotAcquired> Err(LockNotAcquired) when the work never ran
     *
     * @throws InvalidArgumentException when $timeout is negative.
     * @throws LogicException when this connection already holds the lock, or the work calls disconnect().
     */
    #[\NoDiscard('an Err means the work never ran')]
    public function lock(string $name, callable $work, int $timeout = 0): Result;
}

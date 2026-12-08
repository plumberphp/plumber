<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Database\Contract;

use InvalidArgumentException;
use LogicException;
use NandorDudas\Plumber\Database\Error\ConstraintViolation;
use NandorDudas\Plumber\Database\Error\LockNotAcquired;
use NandorDudas\Plumber\Database\Error\RowNotFound;
use NandorDudas\Plumber\Database\ValueObject\Row;
use NandorDudas\Result\Result;

interface DatabaseInterface extends ConnectionInterface
{
    /**
     * Runs a write. A constraint violation is an Err; any other SQL error throws.
     *
     * @param array<array-key, scalar|null> $params
     *
     * @return Result<int, ConstraintViolation> the number of affected rows
     */
    #[\NoDiscard('a constraint violation would go unnoticed')]
    public function execute(string $sql, array $params = []): Result;

    /**
     * @param array<array-key, scalar|null> $params
     */
    #[\NoDiscard]
    public function query(string $sql, array $params = []): RowsInterface;

    /**
     * @param array<array-key, scalar|null> $params
     *
     * @return Result<Row, RowNotFound>
     */
    #[\NoDiscard]
    public function fetchOne(string $sql, array $params = []): Result;

    /**
     * @param array<array-key, scalar|null> $params
     *
     * @return list<Row>
     */
    #[\NoDiscard]
    public function fetchAll(string $sql, array $params = []): array;

    /**
     * @throws LogicException when the driver has no insert ID.
     */
    #[\NoDiscard]
    public function lastInsertId(?string $sequence = null): string;

    /**
     * Runs `$work` in a transaction. Only an Ok commits; an Err rolls back. An exception
     * rolls back and propagates unchanged.
     *
     * @template T
     * @template E
     *
     * @param callable(DatabaseInterface): Result<T, E> $work
     *
     * @return Result<T, E>
     *
     * @throws LogicException when a transaction is already open.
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
     * @throws LogicException when this connection already holds the lock.
     */
    #[\NoDiscard('an Err means the work never ran')]
    public function lock(string $name, callable $work, int $timeout = 0): Result;
}

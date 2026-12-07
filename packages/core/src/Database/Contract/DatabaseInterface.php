<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Database\Contract;

use LogicException;
use NandorDudas\Plumber\Database\Error\ConstraintViolation;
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
}

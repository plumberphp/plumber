---
description: "Run statements in a transaction that commits only on an Ok, retry it after a deadlock, and hold a named lock across processes."
---

# Transactions and locks

## Transactions

`transaction()` runs the work between `BEGIN` and `COMMIT`. **Only an `Ok` commits**: an `Err` rolls back and is
returned, an exception rolls back and propagates. Chain statements with `andThen()`, which runs the next only after an
`Ok`. With `CHECK (balance >= 0)` on the column, an overdraft is a constraint violation, mapped to your error:

```php
$move = <<<'SQL'
    UPDATE
      accounts
    SET
      balance = balance + :delta
    WHERE 1=1
      AND id = :id
    SQL;

$result = $db->transaction(static fn(DatabaseInterface $db): Result => $db
    ->execute($move, ['delta' => -$amount, 'id' => $from])
    ->mapErr(static fn(ConstraintViolation $_): InsufficientFunds => new InsufficientFunds($from))
    ->andThen(static fn(): Result => $db->execute($move, ['delta' => $amount, 'id' => $to])));
```

An overdraft returns `Err(InsufficientFunds)` and changes neither balance. For steps that need earlier values, use
result-php's [`gen()`](https://plumberphp.github.io/result-php/guide/generators).

- A work that forgets its `return` throws a `TypeError`, after the rollback.
- Transactions don't nest: `transaction()`, `disconnect()` or `reset()` inside the work throws `LogicException`.
- A failing `COMMIT` throws its `PDOException`, after the rollback.
- On MySQL and MariaDB, DDL commits at once: keep it out of a transaction that must be atomic.

On PostgreSQL a failed statement, a constraint violation too, aborts the transaction, and its `COMMIT` rolls back. So
return the `Err`: a work that recovers and returns an `Ok` makes `transaction()` throw (`25P02`) rather than report
data that wasn't stored. To carry on, avoid the failure (`ON CONFLICT DO NOTHING`) or roll back to a `SAVEPOINT` taken
before the statement.

<ArchifyDiagram name="database-transaction" title="Life of Database::transaction()" :height="740" />

## Deadlocks, serialization failures and a busy SQLite file

After a deadlock, a serialization failure or a busy SQLite file, `transaction()` rolls back and throws: SQLSTATE
`40001` (MySQL deadlock, PostgreSQL serialization failure), `40P01` (PostgreSQL deadlock), or `HY000` with
`errorInfo[1]` `5` or `6` (SQLite). Nothing retries it, since the work may have sent an email. When it only touches
the database, run it again:

<<< @/examples/app/src/Stock/TransactionRetry.php{php}

A SQLite transaction that **reads, then writes** while another connection writes fails at once, whatever
`PDO::ATTR_TIMEOUT` says: begin with the write, or retry. For a stricter isolation level, send `SET TRANSACTION
ISOLATION LEVEL …` right before `transaction()` on MySQL, or as the work's first statement on PostgreSQL; never `SET
SESSION`, which outlives the request in worker mode.

## Locks

`lock()` runs the work holding a named advisory lock, a mutex across processes (MySQL `GET_LOCK`, PostgreSQL
`pg_try_advisory_lock`, a file lock on SQLite), so a scheduled job doesn't run twice at once:

```php
$result = $db->lock('nightly-report', static fn(DatabaseInterface $db): Result => $db->transaction(
    static fn(DatabaseInterface $db): Result => $db->execute(
        <<<'SQL'
            DELETE FROM
              sessions
            WHERE 1=1
              AND expires < ?
            SQL,
        [$now],
    ),
), timeout: 5);

if ($result->isErr() && $result->unwrapErr() instanceof LockNotAcquired) {
    return; // held elsewhere for 5 seconds: skip this run
}
```

`lock()` waits up to `timeout` seconds (`0` tries once), then returns `Err(LockNotAcquired)` without running the work.
The lock ends when the work returns or throws, or with the connection: put the transaction inside it, as above, so it
outlives the commit.

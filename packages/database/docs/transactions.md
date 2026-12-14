---
description: "Transactions, nesting, retries on deadlocks and serialization failures, advisory locks."
---

# Transactions and locks

## Transactions

`transaction()` runs the work between `BEGIN` and `COMMIT`. **Only an `Ok` commits.** An `Err` rolls back
and is returned. An exception rolls back and propagates.

Two statements chain with `andThen()`: the second runs only if the first returned `Ok`. This transfer has a
`CHECK (balance >= 0)` on the column, so an overdraft is a constraint violation, which becomes the domain's
error:

```php
$result = $db->transaction(static fn(DatabaseInterface $db): Result => $db
    ->execute(
        <<<'SQL'
            UPDATE
              accounts
            SET
              balance = balance - :amount
            WHERE 1=1
              AND id = :id
            SQL,
        ['amount' => $amount, 'id' => $from],
    )
    ->mapErr(static fn(ConstraintViolation $_): InsufficientFunds => new InsufficientFunds($from))
    ->andThen(static fn(): Result => $db->execute(
        <<<'SQL'
            UPDATE
              accounts
            SET
              balance = balance + :amount
            WHERE 1=1
              AND id = :id
            SQL,
        ['amount' => $amount, 'id' => $to],
    )));
```

With account 1 at 100 and account 2 at 0, a transfer of 30 commits (70 and 30). A transfer of 500 returns
`Err(InsufficientFunds)` and both balances stay as they were.

From three steps on, or when a later step needs an earlier value, result-php's `gen()` reads top to
bottom: `yield from $result->bind()` gives the `Ok` value, or ends the work with the `Err`, which rolls
back. Here the second insert fails on a foreign key, and the first insert is undone with it:

```php
use function Plumber\Result\gen;

$result = $db->transaction(static fn(DatabaseInterface $db): Result => gen(
    static function () use ($db, $user, $teamId): Generator {
        $id = yield from $db
            ->execute(
                <<<'SQL'
                    INSERT INTO
                      users (name, email)
                    VALUES
                      (:name, :email)
                    SQL,
                $user->toParams(),
            )
            ->map(static fn(): int => (int) $db->lastInsertId())
            ->mapErr(static fn(ConstraintViolation $_): EmailTaken => new EmailTaken($user->email))
            ->bind();

        // a team id that doesn't exist breaks the foreign key: a ConstraintViolation too
        yield from $db
            ->execute(
                <<<'SQL'
                    INSERT INTO
                      memberships (user_id, team_id)
                    VALUES
                      (:user, :team)
                    SQL,
                ['user' => $id, 'team' => $teamId],
            )
            ->mapErr(static fn(ConstraintViolation $_): TeamNotFound => new TeamNotFound($teamId))
            ->bind();

        return ok($id);
    },
));

// $result is Err(TeamNotFound), and `users` has no new row.
```

The rules around the work:

- It must return a `Result`. A closure that forgets its `return` throws a `TypeError`, after the rollback.
- Transactions don't nest: a second `transaction()` inside the work throws `LogicException`, and so does
  `disconnect()`.
- If the connection dies mid-transaction, the rollback failure doesn't hide the exception your work threw.
- A deadlock or a serialization failure throws, and is never retried for you:
  [retry it yourself](#deadlocks-serialization-failures-and-a-busy-sqlite-file) when the work only touches
  the database.
- A failing `COMMIT` (a deferred constraint, a dead connection) is not an `Err`. It throws the
  `PDOException`, after the transaction is rolled back, or the connection dropped when it can't be.
- DDL (`CREATE`, `ALTER`, `DROP`) on MySQL and MariaDB commits implicitly: the transaction has already ended when the
  work returns, `transaction()` does not commit again, and a rollback after it has nothing to undo. Keep schema
  changes out of a transaction that must be atomic.

### PostgreSQL aborts a failed transaction

On PostgreSQL a failed statement, a constraint violation too, aborts the transaction: nothing more runs in
it, and its `COMMIT` rolls everything back without an error. MariaDB, MySQL and SQLite only undo the failed
statement.

So return the `Err` (or `mapErr()` it into your own) to roll back, and don't recover from it with `catch()`
or `ok()` to carry on. If the work does, `transaction()` throws the `PDOException` (SQLSTATE `25P02`,
"current transaction is aborted") instead of returning an `Ok` for data that was not stored. Any failed
statement counts: `execute()`, a query, a fetch (`fetchOne()`, `fetchAll()`, a `Rows` loop), `lastInsertId()`
with a sequence, a `lock()`.

To carry on after a statement that may fail, avoid the failure (`INSERT … ON CONFLICT DO NOTHING`), or
wrap the statement in a savepoint and roll back to it when it fails, which undoes only that statement:

```php
$result = $db->transaction(static function (DatabaseInterface $db) use ($userId): Result {
    (void) $db->execute('SAVEPOINT badge');
    $badge = $db->execute(
        <<<'SQL'
            INSERT INTO
              badges (user_id, name)
            VALUES
              (?, ?)
            SQL,
        [$userId, 'early'],
    );
    // a badge the user already has is fine: undo that insert only, and carry on
    (void) $db->execute($badge->isOk() ? 'RELEASE SAVEPOINT badge' : 'ROLLBACK TO SAVEPOINT badge');

    return $db->execute(
        <<<'SQL'
            UPDATE
              users
            SET
              onboarded = 1
            WHERE 1=1
              AND id = ?
            SQL,
        [$userId],
    );
});
```

It works the same on MySQL, MariaDB and SQLite, where it is rarely needed: they only undo the failed
statement anyway. There is no helper for it: a savepoint is two statements you can see.

<ArchifyDiagram name="database-transaction" title="Life of Database::transaction()" :height="740" />

### Deadlocks, serialization failures and a busy SQLite file

Two transactions that wait for each other end with the server rolling one back, and `transaction()` throws
its `PDOException` after the rollback. Nothing retries it: the work may have done something outside the
database (sent an email, dispatched an event) that must not happen twice. When it hasn't, run it again:

| Driver | Exception | Means |
|---|---|---|
| MySQL, MariaDB | SQLSTATE `40001`, code `1213` | deadlock: the transaction was rolled back |
| PostgreSQL | SQLSTATE `40P01` | deadlock |
| PostgreSQL | SQLSTATE `40001` | serialization failure (`REPEATABLE READ`, `SERIALIZABLE`), at a statement or at `COMMIT` |
| SQLite | SQLSTATE `HY000`, `errorInfo[1]` `5` or `6` | `SQLITE_BUSY` or `SQLITE_LOCKED`: another connection is writing |

MySQL's lock wait timeout (code `1205`) only undoes the statement that waited, unless the server runs with
`innodb_rollback_on_timeout`: retrying the whole transaction is your call.

```php
use Plumber\{Database\Contract\DatabaseInterface, Result\Result};

/**
 * $work runs again after a deadlock or a serialization failure, so it must only touch the database.
 */
function transactionWithRetry(DatabaseInterface $db, callable $work, int $attempts = 3): Result
{
    for ($attempt = 1; ; ++$attempt) {
        try {
            return $db->transaction($work);
        } catch (PDOException $e) {
            $retry = in_array($e->getCode(), ['40001', '40P01'], true)
                || in_array($e->errorInfo[1] ?? null, [5, 6], true) && $e->getCode() === 'HY000';
            if (!$retry || $attempt >= $attempts) {
                throw $e;
            }

            usleep(random_int(10_000, 50_000) * $attempt); // back off, so both don't collide again
        }
    }
}
```

On SQLite, `PDO::ATTR_TIMEOUT` is how long a statement waits for another connection's write to end, but a
transaction that **reads, then writes** while another connection writes fails at once with `SQLITE_BUSY`,
whatever the timeout: waiting could deadlock the two. Begin the work with its write (the `UPDATE` before the
`SELECT`), or retry it as above.

### Isolation levels

`transaction()` runs at the server's default level: `REPEATABLE READ` on MySQL and MariaDB, `READ
COMMITTED` on PostgreSQL. For one transaction that needs another, set it where each server expects it:

```php
// MySQL, MariaDB: right before transaction(), for the next transaction only
(void) $db->execute('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
$result = $db->transaction($work);

// PostgreSQL: the first statement of the work, before any query
$result = $db->transaction(static function (DatabaseInterface $db) use ($work): Result {
    (void) $db->execute('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');

    return $work($db);
});
```

- On MySQL nothing may run between the two: each statement in autocommit is a transaction of its own, and
  would use the level up. Inside a transaction the `SET` fails (error `1568`). Never use `SET SESSION`: the
  connection, and so the level, outlives the request in a worker.
- SQLite has no levels: its transactions are serializable.
- A stricter level fails more often with a serialization failure (`40001`):
  [retry it](#deadlocks-serialization-failures-and-a-busy-sqlite-file).

### A job queue

Several workers can each claim a different pending job with `FOR UPDATE SKIP LOCKED` (MySQL 8.0+,
MariaDB 10.6+, PostgreSQL 9.5+). The claim and the update must run in one `transaction()`: outside one, each
statement commits at once and `FOR UPDATE` locks nothing.

```php
$job = $db->transaction(static fn(DatabaseInterface $db): Result => $db
    ->fetchOne(<<<'SQL'
        SELECT
          id,
          payload
        FROM
          jobs
        WHERE 1=1
          AND status = 'pending'
        ORDER BY
          id
        LIMIT
          1
        FOR UPDATE SKIP LOCKED
        SQL)
    ->andThen(static fn(Row $job): Result => $db
        ->execute(
            <<<'SQL'
                UPDATE
                  jobs
                SET
                  status = 'running'
                WHERE 1=1
                  AND id = ?
                SQL,
            [$job->int('id')],
        )
        ->map(static fn(): Row => $job)));
// Err(RowNotFound): no pending job
```

SQLite has no `FOR UPDATE`, and needs none: one connection writes at a time. Claim with one statement:

```php
$job = $db->fetchOne(<<<'SQL'
    UPDATE
      jobs
    SET
      status = 'running'
    WHERE 1=1
      AND id = (
        SELECT
          id
        FROM
          jobs
        WHERE 1=1
          AND status = 'pending'
        ORDER BY
          id
        LIMIT
          1
      )
    RETURNING
      id,
      payload
    SQL);
```

A worker that dies leaves its job `running`: store when it started, and put old ones back to `pending`.

## Locks

`lock()` runs work holding a named advisory lock: a mutex across processes and servers (MySQL `GET_LOCK`,
PostgreSQL `pg_try_advisory_lock`, SQLite `flock`). Use it for a scheduled job that must not run twice at
once.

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
    return; // another process held the lock for the whole timeout: skip this run
}
```

`lock()` waits up to `timeout` seconds (`0`, the default, tries once), then returns `Err(LockNotAcquired)`
without running the work. An `Err` of the work itself comes back as it is, so tell them apart by type.

- The lock is released when the work returns or throws, and when the connection dies.
- Taking a lock this connection already holds (the same name) throws `LogicException`.
- Put a transaction inside the lock, as above, so the lock is held until after the commit.
- `$timeout` is the only wait. `innodb_lock_wait_timeout` and `lock_timeout` govern the row and table locks
  the work takes, not this one.
- SQLite has no named locks: `flock()` on a file in the temp directory, keyed by the database path and the
  name. Every in-memory database shares one key space.

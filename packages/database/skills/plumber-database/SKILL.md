---
name: plumber-database
description: Writes data access with plumberphp/database, a Result-based PDO layer with MySQL, PostgreSQL and SQLite drivers. Use when binding the Database in bootstrap.php, writing a repository or SQL, mapping RowNotFound or ConstraintViolation to domain errors, using transactions or advisory locks, writing a driver, or when connections must survive FrankenPHP worker mode.
metadata:
  author: Nandor Dudas
  version: '2026.12.09'
---

# plumber-database

`composer require plumberphp/database`. Namespace `Plumber\Database`. A thin PDO wrapper with MySQL, PostgreSQL
and SQLite drivers. Guide: https://plumberphp.dev/database/

A **repository** is the one class per aggregate that holds the SQL; the rest of the app calls its methods. It
depends on `Contract\DatabaseInterface`, never on a driver.

## Result or exception?

Outcomes the caller can handle are `Result` values (plumberphp/result-php). Defects throw.

| Situation | You get |
| --- | --- |
| `fetchOne()` finds no row | `Err(RowNotFound)` |
| `execute()` breaks a UNIQUE, FOREIGN KEY, NOT NULL or CHECK constraint | `Err(ConstraintViolation)` |
| `lock()` cannot take the lock in time | `Err(LockNotAcquired)` |
| the work of `transaction()` returns an `Err` | rollback, and that `Err` is returned |
| bad SQL, a dead server, a parameter that cannot be bound | an exception (`PDOException`, `InvalidArgumentException`) |
| a `Row` getter on a missing column or another type | `LogicException` |

## Bind it once

```php
$container->set(DatabaseInterface::class, static fn(): DatabaseInterface => new Database(
    MySql::fromEnvironment()->unwrapOrElse(
        static fn(MissingSetting|InvalidSetting $e): never => throw new LogicException($e->message),
    ),
));
```

| Driver (`Driver\…`) | Server | Extension | Construct |
| --- | --- | --- | --- |
| `MySql` | MySQL, MariaDB | `pdo_mysql` | `fromEnvironment()`: `DB_HOST` (`localhost`), `DB_PORT` (3306), `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `DB_CHARSET` (`utf8mb4`), `DB_SSL_CA` |
| `Postgres` | PostgreSQL | `pdo_pgsql` | same variables but no `DB_CHARSET`, port 5432, plus `DB_SSLMODE` |
| `Sqlite` | SQLite | `pdo_sqlite` | `new Sqlite('/path/app.db')`; `new Sqlite()` is in-memory, for tests |

- `fromEnvironment(?array $env = null)` returns `Err(MissingSetting)` (`$name`) or `Err(InvalidSetting)`
  (`$name`, `$reason`); both carry a `$message` to throw as it is ("Set the DB_USERNAME environment
  variable.", "The DB_PORT environment variable must be a port number, 1 to 65535."). Constructors take the
  same values and throw `InvalidArgumentException` for an unusable one.
- PDO options in the constructor's `options` merge over `Database::PDO_DEFAULTS`: exceptions, associative
  fetches, native prepares, no stringified numbers. `MySql` and `Postgres` also default `PDO::ATTR_TIMEOUT`
  to a 10 s connect timeout, and `$driver->attributes` is what their `connect()` passes. `Sqlite` has neither:
  its `PDO::ATTR_TIMEOUT` is how long a statement waits for another connection's write (not in a transaction
  that read first: see Transactions). `MySql` also sets
  `Pdo\Mysql::ATTR_FOUND_ROWS` (`false` in `options` undoes it), so `execute()` counts the rows an `UPDATE`
  matched on every driver, not only the changed ones.
- TLS: `DB_SSL_CA` / `new MySql(…, sslCa: $path)` verifies the server certificate. PostgreSQL:
  `DB_SSL_CA` / `new Postgres(…, sslRootCert: $path)` verifies it too (`verify-full`); add
  `DB_SSLMODE` / `sslMode: SslMode::VerifyCa` (`Enum\SslMode`) to change the mode, which is kept even
  when it verifies nothing (`prefer`). With neither, libpq decides (`PGSSLMODE`, else `prefer`). Use
  `DB_SSL_CA` in production.
- The password is a `SensitiveParameterValue`: never readable from the driver, dumps or logs.
- `DB_SSLMODE` is one of `disable`, `allow`, `prefer`, `require`, `verify-ca`, `verify-full`; an empty
  `DB_SSL_CA` or `DB_SSLMODE` counts as unset.
- The connection opens on the first query. `connect()`, `disconnect()`, `reset()` and `isConnected` are on the
  interface too. `disconnect()` throws `LogicException` inside `transaction()` or `lock()`: the rest of the
  work would run on a new connection, outside the transaction or without the lock.

## Query

| Method | Returns |
| --- | --- |
| `fetchOne(string $sql, array $params = [])` | `Result<Row, RowNotFound>` |
| `fetchAll(string $sql, array $params = [])` | `list<Row>` |
| `execute(string $sql, array $params = [])` | `Result<int, ConstraintViolation>`, the affected rows (an `UPDATE`: the matched ones, changed or not) |
| `query(string $sql, array $params = [])` | `RowsInterface`: `next(): ?Row`, `all(): list<Row>`, `close()`; one `Row` at a time, but pdo_mysql/pdo_pgsql have already received the whole set (see Production) |
| `lastInsertId(?string $sequence = null)` | `string` |
| `transaction(callable(DatabaseInterface): Result $work)` | the work's `Result` |
| `lock(string $name, callable(DatabaseInterface): Result $work, int $timeout = 0)` | the work's `Result`, or `Err(LockNotAcquired)` |

`Row` (`ValueObject\Row`): `public array $columns`, `string()`, `int()`, `float()` (int too), `bool()`
(bool or 0/1), `enum($column, Foo::class)`, `isNull()`. A getter throws `LogicException` when the column
is missing or has another type. `NUMERIC`/`DECIMAL` arrive as strings: `string()`. Nullable column:
`$row->isNull('c') ? null : $row->string('c')`. A `Row` is keyed by column name: two columns with one name
(`u.id`, `t.id` in a join) leave only the last, with no error, so alias them (`u.id AS user_id`).

```php
$row = $db->fetchOne(
    <<<'SQL'
        SELECT
          id,
          role,
          nick
        FROM
          users
        WHERE 1=1
          AND id = ?
        SQL,
    [1],
)->unwrap();

$row->int('id');                                   // 1
$row->enum('role', Role::class);                   // Role::Member, from a backed enum's value
$row->isNull('nick') ? null : $row->string('nick'); // a nullable column
```

## SQL and parameters

Write SQL as a nowdoc (`<<<'SQL'`, quoted: no interpolation), values in `$params`, never in `$sql`.
`$params` is a list for `?` (`[$id]`) or keyed by name for `:name` (`['id' => $id]`, colon optional).
Use `?` for one or two obvious values, names from three up.

```php
$row = $db->fetchOne(
    <<<'SQL'
        SELECT
          id,
          name,
          email
        FROM
          users
        WHERE 1=1
          AND email = :email
        LIMIT
          1
        SQL,
    ['email' => $email],
);
```

`$params` is an array, never an object. Don't pass `jsonSerialize()` (API shape, not columns) or
`get_object_vars()` (every property must then have a placeholder; a `DateTimeImmutable` can't bind).
Write the array at the call site, or one explicit `toParams(): array` on a DTO reused by several
statements.

- Bound with their type: int, bool (1/0 on MySQL/SQLite), null, float (exact shortest form), string,
  backed enum (its value). Anything else (array, `DateTimeImmutable`: format it, `NAN`, `INF`) throws.
- `InvalidArgumentException` before the query runs for mixed list/named keys, a list that isn't keyed
  0, 1, 2… (after `array_filter()`: wrap it in `array_values()`), a name that can't be a placeholder, a name
  given twice, or values that don't match the placeholders. Mago flags mixed keys and wrong value types
  statically.
- SQLite binds a placeholder without a value as NULL (MySQL/PostgreSQL throw), and a repeated name works
  on SQLite and PostgreSQL but throws on MySQL/MariaDB (`HY093`): don't rely on either. Give each place
  its own name with the same value (`:name` / `:nickname`, both `$name`). `Database` never renames them: that
  needs an SQL parser (string literals, comments, `::` casts) that could disagree with PDO's and bind a value
  to the wrong place silently. Users who want it write their own helper or decorator
  (`uniquePlaceholders()` in the docs, "A name used twice").

Every query method is `#[\NoDiscard]`: use the return value, or write `(void) $db->execute(…)` for a
statement whose failure can't happen (DDL in a migration or a test).

## A repository

The repository turns database errors into the domain's own. `RowNotFound` and `ConstraintViolation` carry SQL,
parameters and quoted values for logs, never for clients (`json_encode()` leaves the parameters and the message
out). `ConstraintViolation::$driverCode` tells violations apart on MySQL/MariaDB, where every one is SQLSTATE
`23000`: `1062` duplicate key, `1452` missing parent row, `1451` row still referenced, `1048` NOT NULL.

```php
final readonly class UserRepository
{
    public function __construct(private DatabaseInterface $db) {}

    public function find(int $id): Result // Result<User, UserNotFound>
    {
        return $this->db
            ->fetchOne(
                <<<'SQL'
                    SELECT
                      id,
                      name,
                      email
                    FROM
                      users
                    WHERE 1=1
                      AND id = :id
                    SQL,
                ['id' => $id],
            )
            ->map(self::hydrate(...))
            ->mapErr(static fn(RowNotFound $_): UserNotFound => new UserNotFound($id));
    }

    public function add(NewUser $user): Result // Result<User, EmailTaken>
    {
        return $this->db
            ->execute(
                <<<'SQL'
                    INSERT INTO
                      users (name, email)
                    VALUES
                      (:name, :email)
                    SQL,
                $user->toParams(),
            )
            ->map(fn(): User => new User((int) $this->db->lastInsertId(), $user->name, $user->email))
            ->mapErr(static fn(ConstraintViolation $_): EmailTaken => new EmailTaken($user->email));
    }

    public function rename(int $id, string $name): Result // Result<null, UserNotFound>
    {
        $rows = $this->db
            ->execute(
                <<<'SQL'
                    UPDATE
                      users
                    SET
                      name = :name
                    WHERE 1=1
                      AND id = :id
                    SQL,
                ['name' => $name, 'id' => $id],
            )
            ->expect('Renaming a user cannot violate a constraint.');

        return $rows === 1 ? ok(null) : err(new UserNotFound($id));
    }

    /** @return list<User> */
    public function page(int $afterId, int $limit): array // a list has no "not found": an empty array
    {
        return array_map(self::hydrate(...), $this->db->fetchAll(
            <<<'SQL'
                SELECT
                  id,
                  name,
                  email
                FROM
                  users
                WHERE 1=1
                  AND id > :after
                ORDER BY
                  id
                LIMIT
                  :limit
                SQL,
            ['after' => $afterId, 'limit' => $limit],
        ));
    }

    private static function hydrate(Row $row): User
    {
        return new User($row->int('id'), $row->string('name'), $row->string('email'));
    }
}
```

`NewUser` is a DTO with `name`, `email` and `toParams(): array`. The controller maps these errors to statuses:
the pattern is in the `plumber-php` skill.

- `lastInsertId()` is portable, but only right after an `INSERT` that affected a row: after `INSERT IGNORE`
  or `ON CONFLICT DO NOTHING` it is an id the statement didn't insert, so `->ensure(fn(int $rows): bool =>
  $rows === 1, …)` before reading it. `INSERT … RETURNING` through `fetchOne()` works (not on MySQL), but a
  constraint violation then throws: only `execute()` returns `Err(ConstraintViolation)`. Catch the
  `PDOException` and `return err(ConstraintViolation::from($e) ?? throw $e);` to get the `Err`.
- An aggregate always returns a row: `$db->fetchOne('SELECT COUNT(*) AS n FROM users')->expect('an
  aggregate always returns a row')->int('n')`. `COUNT(*)` is an int everywhere; `SUM()`/`AVG()` are strings
  on MySQL and PostgreSQL (read with `string()`), and so is `COALESCE(MAX(id), 0)` on MySQL over `BIGINT
  UNSIGNED` (select `MAX(id)` alone, then `isNull()`). Alias aggregate columns.
- One statement per `execute()`: SQLite silently runs only the first of two, MySQL and PostgreSQL throw. Load
  a schema file statement by statement, or with `$driver->connect()->exec($schema)` (a file or server, not
  `:memory:`).
- An insert that must not repeat, with `ensure()` turning "inserted nothing" into the domain error (SQLite
  syntax, MySQL has `INSERT IGNORE`, PostgreSQL `ON CONFLICT DO NOTHING`):

  ```php
  $db->execute('INSERT OR IGNORE INTO users (name, email) VALUES (?, ?)', [$name, $email])
      ->ensure(static fn(int $rows): bool => $rows === 1, static fn(): EmailTaken => new EmailTaken($email));
  ```

  The first call is `Ok(1)`, the second `Err(EmailTaken)`.
- result-php methods that cover data access: `map` (row → entity), `mapErr` (database → domain error),
  `andThen` (next statement only on Ok), `ensure` (Ok that fails a condition → Err), `catch` (recover
  from one error class), `match` (both outcomes), `expect('why')` (an Err that can't happen),
  `unwrapOrElse` (controller: Err → HttpException). Don't wrap more than that.

## Test a repository

An in-memory SQLite database needs no server and starts empty for every test:

```php
$db = new Database(new Sqlite()); // in-memory
(void) $db->execute('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT NOT NULL UNIQUE)');
$users = new UserRepository($db);

expect($users->add(new NewUser('Ada', 'ada@example.com'))->unwrap()->id)->toBe(1);
expect($users->add(new NewUser('Ada 2', 'ada@example.com'))->error)->toBeInstanceOf(EmailTaken::class); // duplicate
expect($users->find(9)->error)->toBeInstanceOf(UserNotFound::class);
```

SQLite differs from MySQL and PostgreSQL in the cases listed under "SQL and parameters" and "Transactions": run the
repository against the production engine too (a CI service container) for anything that depends on them.

## Transactions

Only an `Ok` commits. An `Err` rolls back and is returned; an exception rolls back and propagates.
Nested transactions, and `disconnect()` inside the work of `transaction()` or `lock()`, throw
`LogicException`; work that returns anything but a `Result` (a block closure without `return`) throws
`TypeError`. A failing `COMMIT` (a deferred
constraint, a dead connection) throws the `PDOException`, never an `Err`: the transaction is rolled back
first, or the connection dropped.

On PostgreSQL a failed statement (a `ConstraintViolation` too) aborts the transaction: nothing more runs
in it, and its `COMMIT` rolls back without an error. Return the `Err` (or `mapErr()` it) to roll back;
never recover with `catch()` or `ok()` to carry on, or `transaction()` throws the `PDOException` (SQLSTATE
`25P02`) instead of returning an `Ok` for data that was not stored. To carry on after a statement that may
fail, avoid the failure (`ON CONFLICT DO NOTHING`) or wrap it in `SAVEPOINT` / `ROLLBACK TO SAVEPOINT`.
MariaDB, MySQL and SQLite only undo the failed statement.

A deadlock or serialization failure throws after the rollback and is never retried for you (the work may
have side effects outside the database). Retry the whole `transaction()` only when the work touches nothing
else: on SQLSTATE `40001` (MySQL deadlock 1213, PostgreSQL serialization failure, also at `COMMIT`) or
`40P01` (PostgreSQL deadlock), and on SQLite `HY000` with `errorInfo[1]` 5 or 6 (`SQLITE_BUSY`,
`SQLITE_LOCKED`),
with a short random back-off and a few attempts (`transactionWithRetry()` in the docs). On SQLite a
transaction that reads, then writes while another connection writes fails at once with `SQLITE_BUSY`, whatever
`PDO::ATTR_TIMEOUT`: begin the work with its write, or retry it. MySQL 1205 (lock wait timeout) undoes only the
statement.

```php
$db->transaction(static fn(DatabaseInterface $db): Result => $db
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

Three steps or more, or a later step needing an earlier value: `Plumber\Result\gen()`, where
`yield from $result->bind()` gives the Ok value or ends the work with the Err (rolling back):

```php
$db->transaction(static fn(DatabaseInterface $db): Result => gen(static function () use ($db, $user, $teamId): Generator {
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
        ->mapErr(static fn(ConstraintViolation $_): TeamNotFound => new TeamNotFound($teamId)) // foreign key
        ->bind();

    return ok($id);
}));
```

Isolation level for one transaction: on MySQL/MariaDB `execute('SET TRANSACTION ISOLATION LEVEL
SERIALIZABLE')` immediately before `transaction()` (next transaction only; nothing in between, never `SET
SESSION` in a worker); on PostgreSQL the same statement as the first one inside the work. SQLite has no levels.
To carry on after a failed statement inside a PostgreSQL transaction: `SAVEPOINT s`, the statement, then
`RELEASE SAVEPOINT s` on `Ok` or `ROLLBACK TO SAVEPOINT s` on `Err` (no helper exists).

Job queue: inside one `transaction()`, `fetchOne("SELECT id, payload FROM jobs WHERE status = 'pending' ORDER BY id
LIMIT 1 FOR UPDATE SKIP LOCKED")` then `execute("UPDATE jobs SET status = 'running' WHERE id = ?")` (MySQL 8.0+,
MariaDB 10.6+, PostgreSQL 9.5+). Outside a transaction `FOR UPDATE` locks nothing. SQLite: one
`UPDATE … WHERE id = (SELECT … LIMIT 1) RETURNING id, payload` through `fetchOne()`.

Order reservation pattern (docs: "Example: reserving an order's stock", class `OrderStock`):
- Status machine `pending → reserved → paid | released`; every step is a compare-and-set
  `UPDATE orders SET status = :to … WHERE id = :id AND status = :from`. 0 rows → read the status →
  `Err(OrderNotFound)` or `Err(WrongStatus($status))`. A resend gets `WrongStatus(reserved|paid)`: answer 200.
- Each step runs in `lock("order-{$id}")` (→ `Err(OrderBusy)`, 409) around `transactionWithRetry()`; the lock stays
  outside the transaction so it outlives the `COMMIT`.
- Stock: per line, in product id order, `UPDATE products SET stock = stock - :quantity WHERE id = :product AND
  stock >= :needed` (two names: MySQL refuses a repeated one). 0 rows → `return err(new OutOfStock(...))`, which
  rolls back the claim and earlier lines. `release()` adds the quantities back.
- `releaseExpired($now)` for a scheduled job, no lock of its own. Caller passes times; store them in UTC. Side
  effects only after `Ok`; `PDOException` (lost connection, failed `COMMIT`, a third deadlock) → 503.

## Locks

A named advisory lock: a mutex across processes and servers (MySQL `GET_LOCK`, PostgreSQL
`pg_try_advisory_lock`, SQLite `flock` on a temp file). Waits up to `$timeout` seconds (0: tries once),
else returns `Err(LockNotAcquired{name, timeout})` without running the work. Released when the work
returns or throws, and when the connection dies. Taking a lock this connection already holds throws.
Use it for jobs that must not run twice at once (cron); a transaction alone doesn't stop that.

A second caller that cannot get the lock gets the error and the work does not run:

```php
$result = $db->lock('nightly', static fn(): Result => ok('ran'), timeout: 0);

$result->match(
    ok: static fn(string $done) => print $done,
    err: static fn(LockNotAcquired $e) => print "{$e->name} is already running\n", // `name`, `timeout`
);
```

Lock and transaction: lock outside, transaction inside, so the lock is held until after the commit.

```php
$db->lock('audit-archive', static fn(DatabaseInterface $db): Result => $db->transaction(
    static fn(DatabaseInterface $db): Result => archiveOldEntries($db),
), timeout: 5);
```

## Worker mode

The connection outlives requests. Bind the database with `set()` (as above), so every request reuses one
connection; a `factory()` binding opens a new connection on every `get()`.

```php
// Wrong in a worker: a connection per get(), none ever reused.
$container->factory(DatabaseInterface::class, static fn(): DatabaseInterface => new Database(new Sqlite('/data/app.db')));

// Right: one Database, one connection, opened on the first query.
$container->set(DatabaseInterface::class, static fn(): DatabaseInterface => new Database(new Sqlite('/data/app.db')));
```

When the driver recognises a lost connection, `Database` drops it and the next query reconnects. Only the
**prepare** is retried, once, outside a transaction; a statement that failed while executing is never re-sent. On
PostgreSQL the first statement after a drop throws and the next one reconnects. Inside `transaction()` or `lock()`
a lost connection is never replaced until the work returns: every later query of the work fails on the dead
connection too, never running outside the transaction or without the lock. Keep server idle timeouts above the
worker's quietest stretch. A query that ran in the last 5 seconds skips the prepare (up to 32 prepared statements
are kept, keyed by SQL text, dropped with the connection; inside a transaction a statement that returns rows is
prepared anew): a connection that dies within those 5 seconds fails the
one statement that finds it, and the next query reconnects.

A worker keeps the session too: a `SET search_path`, a temp table or a raw `BEGIN` of one request is still there for
the next. Call `$db->reset()` after each request, e.g. in an outermost middleware (`try { return
$handler->handle($request); } finally { $db->reset(); }`, as `docs/production.md` shows). It rolls back a stray
transaction, then PostgreSQL runs `RESET SESSION AUTHORIZATION; RESET ALL`, drops advisory locks, `LISTEN`s and
cursors in one round trip, keeping the prepared statements; SQLite and MySQL only roll back. Left in place:
PostgreSQL temp tables and `PREPARE`d statements; MySQL user variables, `SET SESSION` and temp tables (PDO has no
`COM_RESET_CONNECTION`); SQLite temp tables and `PRAGMA`s: `disconnect()` for those. A lost connection or a failed
reset drops the connection instead of throwing; inside `transaction()` or `lock()` it throws `LogicException`.

Slow-query logging: no hook on `Database`. Write a decorator implementing `DatabaseInterface` that times
`execute`/`query`/`fetchOne`/`fetchAll` and passes **itself** to the work: `transaction(fn() => $work($this))`,
`lock($name, fn() => $work($this), $timeout)`, so statements inside them are timed too (`TimedDatabase` in the
docs). Bind it once; its callback lives as long as the worker.

## Production

TLS settings above; least-privilege runtime user, migrations as another user (this package runs none);
server-side statement timeouts (`ALTER ROLE app SET statement_timeout = '5s'`); `LIMIT` on every list
and on `fetchOne()` without a unique key (pdo_mysql/pdo_pgsql receive whole result sets, `query()`
too); PgBouncer transaction mode needs `max_prepared_statements` (1.21+) or
`PDO::ATTR_EMULATE_PREPARES => true`; bind instants as UTC strings; SQLite files: `PRAGMA journal_mode
= WAL` once. Checklist: https://plumberphp.dev/database/production#production-checklist

## Your own driver

Implement `Contract\DriverInterface`, five methods: `connect(): PDO` (pass `Database::PDO_DEFAULTS`),
`isConnectionLost(PDOException $e): bool`, decided from the driver's real error codes (SQLSTATE class
`08` at least; return `false` if it can't lose a connection), `isParameterMismatch(PDOException $e): bool`,
this server's own signal that the parameters don't fit the placeholders (`Database` already recognises the
standard `HY093` and throws `InvalidArgumentException`, so report only the server-specific variant, else
return `false`), and
`tryLock(PDO $pdo, string $name): bool` / `unlock(PDO $pdo, string $name): void` for `lock()` (a
session-level advisory lock that ends with the connection; `tryLock()` doesn't wait, `Database` polls;
derive the server lock key so untrusted names can't collide). Without locks, `tryLock()` may throw. To make
`Database::reset()` clear the session, implement `Contract\ResettableDriverInterface` (`reset(PDO $pdo): void`,
one round trip, keep the prepared statements); without it `reset()` only rolls back.

---
name: plumber-database
description: Writes data access with plumberphp/database, a Result-based PDO layer with MySQL, PostgreSQL and SQLite drivers. Use when binding the Database in bootstrap.php, writing a repository or SQL, mapping RowNotFound or ConstraintViolation to domain errors, using transactions or advisory locks, writing a driver, or when connections must survive FrankenPHP worker mode.
metadata:
  author: Nandor Dudas
  version: '2026.12.18'
---

# plumber-database

`composer require plumberphp/database`. Namespace `Plumber\Database`. A thin PDO wrapper. Guide:
https://plumberphp.dev/database/

A repository is the one class per aggregate that holds the SQL. It depends on `Contract\DatabaseInterface`, never
on a driver.

## Result or exception?

| Situation | You get |
| --- | --- |
| `fetchOne()` finds no row | `Err(RowNotFound)` |
| `execute()` breaks a UNIQUE, FOREIGN KEY, NOT NULL or CHECK constraint | `Err(ConstraintViolation)` |
| `lock()` cannot take the lock in time | `Err(LockNotAcquired)` |
| the work of `transaction()` returns an `Err` | rollback, and that `Err` is returned |
| bad SQL, a dead server, a parameter that cannot be bound | an exception (`PDOException`, `InvalidArgumentException`) |
| `fromEnvironment()` finds an unset or unusable variable, or a `DB_HOST` off this machine without `DB_SSL_CA` or `DB_SSLMODE` | `Exception\InvalidConfiguration`, naming it (`DB_SSL_CA`) |
| a `Row` getter on a missing column or another type, or `json_encode()` of a `Row` | `LogicException` |

## Bind it once

```php
$container->set(DatabaseInterface::class, static fn(): DatabaseInterface => new Database(MySql::fromEnvironment()));
```

| Driver (`Driver\…`) | Extension | `fromEnvironment()` reads |
| --- | --- | --- |
| `MySql` (MySQL, MariaDB) | `pdo_mysql` | `DB_HOST` (`localhost`), `DB_PORT` (3306), `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `DB_CHARSET` (`utf8mb4`), `DB_SSL_CA`, `DB_SSLMODE` (`disable`, `verify`) |
| `Postgres` | `pdo_pgsql` | the same, no `DB_CHARSET`, port 5432, `DB_SSLMODE` is libpq's `sslmode` |
| `Sqlite` | `pdo_sqlite` | `DB_PATH` (required); `new Sqlite()` is in-memory, for tests |

- `fromEnvironment(?array $env = null)` throws `Exception\InvalidConfiguration` (an `InvalidArgumentException`;
  `$setting` names the variable) with a message to show as it is. Never catch it: a boot without its database can't
  go on. Constructors throw it too, naming the argument.
- The constructor's `options` merge over `Database::PDO_DEFAULTS` (exceptions, associative fetches, native
  prepares, no stringified numbers). `MySql` and `Postgres` default `PDO::ATTR_TIMEOUT` to a 10 s connect timeout;
  on `Sqlite` it is how long a statement waits for another connection's write. `MySql` sets
  `Pdo\Mysql::ATTR_FOUND_ROWS`, so `execute()` counts the rows an `UPDATE` matched, changed or not.
- TLS: `DB_SSL_CA` / `sslCa:` verifies the MySQL certificate; PostgreSQL `DB_SSL_CA` / `sslRootCert:` verifies with
  `verify-full`, and `DB_SSLMODE` / `sslMode: SslMode::VerifyCa` (`Enum\SslMode`) changes the mode. Without either,
  `fromEnvironment()` throws for a `DB_HOST` other than `localhost`, a loopback address or a PostgreSQL socket
  directory, and for libpq's `PGHOSTADDR` off this machine or any `PGSERVICE`: set `DB_SSL_CA`, or
  `DB_SSLMODE=disable` on a network you trust (a Compose network), never both. Constructors don't check the host. An
  empty `DB_SSL_CA` or `DB_SSLMODE` counts as unset.
- The password is a `SensitiveParameterValue`. The connection opens on the first query. `connect()`,
  `disconnect()`, `reset()` and `isConnected` are on the interface; `disconnect()` throws `LogicException` inside
  `transaction()` or `lock()`.

## Query

| Method | Returns |
| --- | --- |
| `fetchOne(string $sql, array $params = [])` | `Result<Row, RowNotFound>` |
| `fetchAll(…)` | `list<Row>` |
| `execute(…)` | `Result<int, ConstraintViolation>`, the affected rows |
| `query(…)` | `RowsInterface`: `next(): ?Row`, `all()`, `close()` (pdo_mysql/pdo_pgsql have already received the whole set) |
| `lastInsertId(?string $sequence = null)` | `int`; `LogicException` when there is none |
| `script(string $sql)` | nothing: a schema or migration (several statements, no parameters, never request data) |
| `transaction(callable(DatabaseInterface): Result $work)` | the work's `Result` |
| `lock(string $name, callable(DatabaseInterface): Result $work, int $timeout = 0)` | the work's `Result`, or `Err(LockNotAcquired)` |

Every query method is `#[\NoDiscard]`: use the result, or `(void) $db->execute(…)` for a statement that cannot
fail (DDL in a migration or test).

`Row` (`ValueObject\Row`): `public array $columns`, `string()`, `int()`, `float()`, `bool()`, `enum($column,
Foo::class)`, `isNull()`. A getter throws `LogicException` for a missing column or another type. `NUMERIC` and
`DECIMAL` arrive as strings. A `Row` is keyed by column name: two columns with one name (`u.id`, `t.id`) leave
only the last, with no error, so alias them. Never return a `Row` from a controller: map it to a type of your own.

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

Write SQL as a nowdoc (`<<<'SQL'`), values in `$params`, never in `$sql`. `$params` is a list for `?` or keyed by
name for `:name`; use `?` for one or two values, names from three up.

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

- `$params` is an array, never an object: not `jsonSerialize()` (API shape), not `get_object_vars()`. Write the
  array at the call site, or one `toParams(): array` on a DTO.
- Bound with their type: int, bool, null, float, string, backed enum (its value). Anything else (array,
  `DateTimeImmutable`, `NAN`) throws.
- `InvalidArgumentException` before the query runs for mixed list/named keys, a list not keyed 0, 1, 2…
  (`array_values()` after `array_filter()`), a bad or doubled name, or values that don't match the placeholders.
- A repeated name works on SQLite and PostgreSQL but throws on MySQL (`HY093`); SQLite binds a placeholder with no
  value as NULL. Give each place its own name (`:name` / `:nickname`).
- One statement per `execute()`: SQLite silently runs only the first of two. A failing `script()` statement
  throws; MySQL and SQLite keep the ones before it, PostgreSQL rolls the script back.
- A placeholder binds a value, never a column or a keyword. Map a client's sort key, direction included, with `match`
  to an `ORDER BY` you wrote (an unknown key: your default, or a 400), and interpolate only that string, in a heredoc;
  never the key.
- A bound `LIKE` pattern still reads `%` and `_` as wildcards (`50%` finds `500`): bind
  `'%' . strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%'` to `LIKE :pattern ESCAPE '!'`. Not
  `ESCAPE '\'`: MySQL can't parse it.

## A repository

`RowNotFound` and `ConstraintViolation` carry SQL, parameters and values for logs, never for clients.
`ConstraintViolation::$driverCode` tells violations apart on MySQL, where all are SQLSTATE `23000`: `1062`
duplicate key, `1452` missing parent, `1451` still referenced, `1048` NOT NULL.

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
            ->map(fn(): User => new User($this->db->lastInsertId(), $user->name, $user->email))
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

    private static function hydrate(Row $row): User
    {
        return new User($row->int('id'), $row->string('name'), $row->string('email'));
    }
}
```

A list method has no "not found": `array_map(self::hydrate(...), $this->db->fetchAll(…))`, an empty array when
nothing matches. `NewUser` is a DTO with `name`, `email` and `toParams(): array`. The controller maps these errors to statuses (see
the `plumber-php` skill).

- `lastInsertId()` is right only after an `INSERT` that affected a row. After `INSERT IGNORE` or `ON CONFLICT DO
  NOTHING` use `ensure()` first (below). `INSERT … RETURNING` through `fetchOne()` works (not on MySQL), but a
  constraint violation then throws: catch the `PDOException` and `return err(ConstraintViolation::from($e) ??
  throw $e);`.
- An aggregate always returns a row: `->expect('an aggregate always returns a row')->int('n')`. `COUNT(*)` is an
  int; `SUM()`/`AVG()` are strings on MySQL and PostgreSQL. Alias aggregate columns.
- An insert that must not repeat (SQLite syntax; MySQL `INSERT IGNORE`, PostgreSQL `ON CONFLICT DO NOTHING`):

  ```php
  $db->execute('INSERT OR IGNORE INTO users (name, email) VALUES (?, ?)', [$name, $email])
      ->ensure(static fn(int $rows): bool => $rows === 1, static fn(): EmailTaken => new EmailTaken($email));
  ```

  The first call is `Ok(1)`, the second `Err(EmailTaken)`.
- result-php methods for data access: `map` (row to entity), `mapErr` (database to domain error), `andThen`,
  `ensure`, `catch`, `match`, `expect('why')` (an Err that can't happen), `unwrapOrElse` (controller: Err to
  `HttpException`).

## Test a repository

An in-memory SQLite database needs no server and starts empty for every test:

```php
$db = new Database(new Sqlite()); // in-memory
$db->script('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT NOT NULL UNIQUE)');
$users = new UserRepository($db);

expect($users->add(new NewUser('Ada', 'ada@example.com'))->unwrap()->id)->toBe(1);
expect($users->add(new NewUser('Ada 2', 'ada@example.com'))->error)->toBeInstanceOf(EmailTaken::class); // duplicate
expect($users->find(9)->error)->toBeInstanceOf(UserNotFound::class);
```

SQLite differs from MySQL and PostgreSQL in the cases above: run the repository against the production engine too.

## Transactions

Only an `Ok` commits. An `Err` rolls back and is returned; an exception rolls back and propagates. A nested
transaction throws `LogicException`; work that returns anything but a `Result` throws `TypeError`. A failing
`COMMIT` (a deferred constraint, a dead connection) throws the `PDOException`, never an `Err`.

On PostgreSQL a failed statement (a `ConstraintViolation` too) aborts the transaction. Return the `Err` to roll
back; never recover with `catch()` or `ok()` to carry on, or `transaction()` throws (SQLSTATE `25P02`). To carry on,
avoid the failure (`ON CONFLICT DO NOTHING`) or use `SAVEPOINT s`, then `RELEASE SAVEPOINT s` or `ROLLBACK TO
SAVEPOINT s`. MySQL and SQLite only undo the failed statement.

A deadlock or serialization failure throws after the rollback and is never retried for you. Retry the whole
`transaction()` only when the work touches nothing else: on SQLSTATE `40001` or `40P01`, and on SQLite `HY000` with
`errorInfo[1]` 5 or 6, with a short random back-off (`transactionWithRetry()` in the docs). On SQLite a transaction
that reads, then writes while another connection writes fails at once with `SQLITE_BUSY`: begin with the write.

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

Three steps or more, or a later step needing an earlier value: `Plumber\Result\gen()`, where `yield from
$result->bind()` gives the Ok value or ends the work with the Err (rolling back):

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
        ->map(static fn(): int => $db->lastInsertId())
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

Isolation level for one transaction: on MySQL `execute('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE')` right before
`transaction()` (never `SET SESSION` in a worker); on PostgreSQL as the first statement inside the work. A job queue (`FOR UPDATE SKIP LOCKED` inside one `transaction()`)
is in https://plumberphp.dev/database/transactions
and a stock reservation in https://plumberphp.dev/cookbook/reserve-stock.

## Locks

A named advisory lock, a mutex across processes and servers (MySQL `GET_LOCK`, PostgreSQL `pg_try_advisory_lock`,
SQLite `flock`). It waits up to `$timeout` seconds (0 tries once), else returns `Err(LockNotAcquired{name,
timeout})` without running the work. It is released when the work returns or throws, or the connection dies.
Taking a lock this connection already holds throws. Use it for jobs that must not run twice at once.

```php
$result = $db->lock('nightly', static fn(): Result => ok('ran'), timeout: 0);

$result->match(
    ok: static fn(string $done) => print $done,
    err: static fn(LockNotAcquired $e) => print "{$e->name} is already running\n",
);
```

With a transaction, lock outside and transaction inside, so the lock is held until after the commit:

```php
$db->lock('audit-archive', static fn(DatabaseInterface $db): Result => $db->transaction(
    static fn(DatabaseInterface $db): Result => archiveOldEntries($db),
), timeout: 5);
```

## Worker mode

The connection outlives requests. Bind with `set()`, so every request reuses one connection; a `factory()` binding
opens a new connection on every `get()`.

```php
// Wrong in a worker: a connection per get(), none ever reused.
$container->factory(DatabaseInterface::class, static fn(): DatabaseInterface => new Database(new Sqlite('/data/app.db')));

// Right: one Database, one connection, opened on the first query.
$container->set(DatabaseInterface::class, static fn(): DatabaseInterface => new Database(new Sqlite('/data/app.db')));
```

- A lost connection is dropped and the next query reconnects. Only the prepare is retried, once, outside a
  transaction; a statement that failed while executing is never re-sent. Inside `transaction()` or `lock()` a lost
  connection is not replaced until the work returns. Keep server idle timeouts above the worker's quietest stretch.
- A worker keeps the session: a `SET search_path`, a temp table or a raw `BEGIN` survives into the next request.
  Call `$db->reset()` after each request, in an outermost middleware (`try { return $handler->handle($request); }
  finally { $db->reset(); }`). It rolls back a stray transaction; PostgreSQL also runs `RESET SESSION
  AUTHORIZATION; RESET ALL`. Temp tables, MySQL user variables and `SET SESSION`, and SQLite `PRAGMA`s stay:
  `disconnect()` for those. Inside `transaction()` or `lock()` a failed reset throws `LogicException`.
- Slow-query logging: no hook. Write a decorator implementing `DatabaseInterface` that times the query methods and
  passes itself to the work of `transaction()` and `lock()` (`TimedDatabase` in the docs). Bind it once.

## Production

Least-privilege runtime user, migrations as another user (this package runs none); server-side statement timeouts;
`LIMIT` on every list; PgBouncer transaction mode needs `max_prepared_statements` (1.21+) or
`PDO::ATTR_EMULATE_PREPARES => true`; bind instants as UTC strings; SQLite: `PRAGMA journal_mode = WAL` once.
Checklist: https://plumberphp.dev/database/#workers-and-production

## Your own driver

Implement `Contract\DriverInterface`: `connect(): PDO` (pass `Database::PDO_DEFAULTS`); `isConnectionLost(PDOException
$e): bool` (SQLSTATE class `08` at least); `isParameterMismatch(PDOException $e): bool` (the server's own signal;
`HY093` is handled); `tryLock(PDO $pdo, string $name): bool` and `unlock(PDO $pdo, string $name): void` (a
session-level advisory lock; `tryLock()` doesn't wait; derive the key so untrusted names can't collide; without
locks it may throw). `Contract\ResettableDriverInterface` (`reset(PDO $pdo): void`, one round trip, keep the prepared
statements) makes `reset()` clear the session; without it `reset()` only rolls back.

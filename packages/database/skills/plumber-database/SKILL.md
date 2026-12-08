---
name: plumber-database
description: Writes data access with plumberphp/database, a Result-based PDO layer with MySQL, PostgreSQL and SQLite drivers. Use when binding the Database in bootstrap.php, writing a repository or SQL, mapping RowNotFound or ConstraintViolation to domain errors, using transactions or advisory locks, writing a driver, or when connections must survive FrankenPHP worker mode.
metadata:
  author: Nandor Dudas
  version: '2026.12.08'
---

# plumber-database

`composer require plumberphp/database`. Namespace `Plumber\Database`. A thin PDO
wrapper: **expected outcomes are `Result` values** (a missing row, a constraint violation), everything
else throws (bad SQL, a dead server). Guide: https://plumberphp.dev/database/

## Bind it once

```php
$container->set(DatabaseInterface::class, static fn(): DatabaseInterface => new Database(
    MySql::fromEnvironment()->unwrapOrElse(
        static fn(MissingSetting|InvalidSetting $e): never => throw new LogicException("{$e->name} is not usable."),
    ),
));
```

| Driver (`Driver\…`) | Server | Extension | Construct |
| --- | --- | --- | --- |
| `MySql` | MySQL, MariaDB | `pdo_mysql` | `fromEnvironment()`: `DB_HOST`, `DB_PORT` (3306), `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `DB_CHARSET` (`utf8mb4`) |
| `Postgres` | PostgreSQL | `pdo_pgsql` | same variables but `DB_CHARSET`, port 5432 |
| `Sqlite` | SQLite | `pdo_sqlite` | `new Sqlite('/path/app.db')`; `new Sqlite()` is in-memory, for tests |

- `fromEnvironment(?array $env = null)` returns `Err(MissingSetting)` (`$name`) or `Err(InvalidSetting)`
  (`$name`, `$reason`). Constructors take the same values and throw `InvalidArgumentException` for an
  unusable one.
- PDO options in the constructor's `options` merge over `Database::PDO_DEFAULTS`: exceptions, associative
  fetches, native prepares, no stringified numbers.
- The connection opens on the first query.
- Repositories depend on `Contract\DatabaseInterface`, never on a driver.

## Query

| Method | Returns |
| --- | --- |
| `fetchOne(string $sql, array $params = [])` | `Result<Row, RowNotFound>` |
| `fetchAll(string $sql, array $params = [])` | `list<Row>` |
| `execute(string $sql, array $params = [])` | `Result<int, ConstraintViolation>`, the affected rows |
| `query(string $sql, array $params = [])` | `RowsInterface`: `next(): ?Row`, `all(): list<Row>`, `close()`; streams |
| `lastInsertId(?string $sequence = null)` | `string` |
| `transaction(callable(DatabaseInterface): Result $work)` | the work's `Result` |
| `lock(string $name, callable(DatabaseInterface): Result $work, int $timeout = 0)` | the work's `Result`, or `Err(LockNotAcquired)` |

`Row` (`ValueObject\Row`): `public array $columns`, `string()`, `int()`, `float()` (int too), `bool()`
(bool or 0/1), `enum($column, Foo::class)`, `isNull()`. A getter throws `LogicException` when the column
is missing or has another type. `NUMERIC`/`DECIMAL` arrive as strings: `string()`. Nullable column:
`$row->isNull('c') ? null : $row->string('c')`.

## Parameters

Never interpolate values into `$sql`. `$params` is a list for `?` (`[$id]`) or keyed by name for `:name`
(`['id' => $id]`, colon optional). Use `?` for one or two obvious values, names from three up.

- Bound with their type: int, bool (1/0 on MySQL/SQLite), null, float (exact shortest form), string,
  backed enum (its value). Anything else (array, `DateTimeImmutable`: format it, `NAN`, `INF`) throws.
- `InvalidArgumentException` before the query runs for mixed list/named keys, a name that can't be a
  placeholder, a name given twice, or values that don't match the placeholders. Mago flags mixed keys
  and wrong value types statically.
- SQLite binds a placeholder without a value as NULL (MySQL/PostgreSQL throw), and allows a repeated
  name (they don't): don't rely on either.

Every query method is `#[\NoDiscard]`: use the return value, or write `(void) $db->execute(…)` for a
statement whose failure can't happen (DDL in a migration or a test).

## Map to domain errors

The repository turns database errors into the domain's own; `RowNotFound` and `ConstraintViolation`
carry SQL and parameters for logs, never for clients.

```php
public function find(int $id): Result // Result<User, UserNotFound>
{
    return $this->db
        ->fetchOne('SELECT id, name, email FROM users WHERE id = ?', [$id])
        ->map(static fn(Row $row): User => User::fromRow($row))
        ->mapErr(static fn(RowNotFound $_): UserNotFound => new UserNotFound($id));
}

public function add(NewUser $user): Result // Result<User, EmailTaken>
{
    return $this->db
        ->execute('INSERT INTO users (name, email) VALUES (?, ?)', [$user->name, $user->email])
        ->map(fn(): User => new User((int) $this->db->lastInsertId(), $user->name, $user->email))
        ->mapErr(static fn(ConstraintViolation $_): EmailTaken => new EmailTaken($user->email));
}
```

## Transactions

Only an `Ok` commits. An `Err` rolls back and is returned; an exception rolls back and propagates.
Nested transactions are refused.

```php
$db->transaction(static fn(DatabaseInterface $db): Result =>
    $db->execute('UPDATE accounts SET balance = balance - ? WHERE id = ?', [$amount, $from])
        ->andThen(fn() => $db->execute('UPDATE accounts SET balance = balance + ? WHERE id = ?', [$amount, $to])),
);
```

## Locks

A named advisory lock: a mutex across processes and servers (MySQL `GET_LOCK`, PostgreSQL
`pg_try_advisory_lock`, SQLite `flock` on a temp file). Waits up to `$timeout` seconds (0: tries once),
else returns `Err(LockNotAcquired{name, timeout})` without running the work. Released when the work
returns or throws, and when the connection dies. Taking a lock this connection already holds throws.
Use it for jobs that must not run twice at once (cron); a transaction alone doesn't stop that.

Lock and transaction: lock outside, transaction inside, so the lock is held until after the commit.

```php
$db->lock('audit-archive', static fn(DatabaseInterface $db): Result => $db->transaction(
    static fn(DatabaseInterface $db): Result => …,
), timeout: 5);
```

## Worker mode

The connection outlives requests. When the driver recognises a lost connection, `Database` drops it and
the next query reconnects. Only the **prepare** is retried, once, outside a transaction; a statement that
failed while executing is never re-sent. On PostgreSQL the first statement after a drop throws and the
next one reconnects. Inside `transaction()` or `lock()` a lost connection is never replaced until the
work returns: every later query of the work fails on the dead connection too, never running outside the
transaction or without the lock. Keep server idle timeouts above the worker's quietest stretch.

## Your own driver

Implement `Contract\DriverInterface`: `connect(): PDO` (pass `Database::PDO_DEFAULTS`) and
`isConnectionLost(PDOException $e): bool`, decided from the driver's real error codes (SQLSTATE class
`08` at least; return `false` if it can't lose a connection).

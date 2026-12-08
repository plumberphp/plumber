# plumber-database

`composer require nandordudas/plumber-database`. Namespace `NandorDudas\Plumber\Database`. A thin PDO
wrapper: **expected outcomes are `Result` values** (a missing row, a constraint violation), everything
else throws (bad SQL, a dead server). Guide: https://nandordudas.github.io/plumber-php/guide/database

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

`Row` (`ValueObject\Row`): `public array $columns`, `string($column)`, `int($column)`; a typed getter
throws `LogicException` when the column has another type.

Always pass values as `$params` with `?` placeholders; never interpolate them into `$sql`.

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

## Worker mode

The connection outlives requests. When the driver recognises a lost connection, `Database` drops it and
the next query reconnects. Only the **prepare** is retried, once, outside a transaction; a statement that
failed while executing is never re-sent. On PostgreSQL the first statement after a drop throws and the
next one reconnects. Keep server idle timeouts above the worker's quietest stretch.

## Your own driver

Implement `Contract\DriverInterface`: `connect(): PDO` (pass `Database::PDO_DEFAULTS`) and
`isConnectionLost(PDOException $e): bool`, decided from the driver's real error codes (SQLSTATE class
`08` at least; return `false` if it can't lose a connection).

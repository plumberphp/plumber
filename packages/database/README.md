# plumber-database

A thin PDO layer for PHP 8.5 where **expected outcomes are `Result` values** (a missing row, a constraint
violation) and **everything else throws** (bad SQL, a dead server). Built for
[Plumber PHP](https://github.com/plumberphp/plumber), usable anywhere: it depends on PDO and
[result-php](https://github.com/nandordudas/result-php) only.

```bash
composer require plumberphp/database
```

```php
use Plumber\Database\Database;
use Plumber\Database\Driver\Postgres;
use Plumber\Database\Error\InvalidSetting;
use Plumber\Database\Error\MissingSetting;

// An Err says which variable to fix; unwrap() would throw "Called unwrap() on Err" and hide it.
$db = new Database(Postgres::fromEnvironment()->unwrapOrElse( // or new MySql(...), new Sqlite('app.db')
    static fn(MissingSetting|InvalidSetting $e): never => throw new LogicException($e->message),
));

$user = $db->fetchOne( // Ok(Row) | Err(RowNotFound)
    <<<'SQL'
        SELECT id, name
        FROM users
        WHERE id = :id
        SQL,
    ['id' => $id],
);
$added = $db->execute('INSERT INTO users (email) VALUES (?)', [$email]);         // Ok(int) | Err(ConstraintViolation)
$moved = $db->transaction(fn($db) => $db->execute(/* ... */));                  // commits only an Ok
```

- **Drivers**: `MySql` (MySQL, MariaDB), `Postgres`, `Sqlite`. Any other PDO driver is one
  `DriverInterface` away: `connect(): PDO`, `isConnectionLost(PDOException): bool`, `tryLock()` and
  `unlock()`.
- **Production settings**: TLS with a verified server certificate when `DB_SSL_CA` is set (unset: no TLS
  on MySQL, libpq's default on PostgreSQL), a 10-second connect timeout, and a password no dump, log or
  serialization shows.
- **Long-lived workers**: a lost connection (server restart, idle timeout) is dropped, so the next
  query reconnects instead of failing until the worker restarts. A statement that may have run is
  never sent twice.
- **Typed parameters**: `[$id]` for `?`, `['id' => $id]` for `:id`. Ints, bools, nulls, floats (never
  rounded) and backed enums bind with their type; mixed keys, unknown names and other mistakes that would
  bind the wrong value throw before the query runs. `Row` reads them back: `int()`, `bool()`, `float()`,
  `enum()`, `isNull()`.
- **Locks**: `$db->lock('nightly-report', fn($db) => ..., timeout: 5)` runs the work holding a named
  advisory lock (MySQL `GET_LOCK`, Postgres `pg_try_advisory_lock`, SQLite `flock`), or returns
  `Err(LockNotAcquired)`. The lock is released when the work ends, and with the connection if it dies.
- **Configuration**: `fromEnvironment()` returns `Err(MissingSetting|InvalidSetting)` and refuses
  values that would inject DSN parameters or cut the DSN short (a NUL byte).

Documentation: [Plumber PHP → Database](https://plumberphp.dev/database/).

## Development

```bash
composer install
composer check   # validate, format, lint, analyze, test
```

MIT licensed.

This is a read-only split of [plumberphp/plumber](https://github.com/plumberphp/plumber) (`packages/database`).
Issues and pull requests go there.

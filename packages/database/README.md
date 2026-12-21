# plumber-database

[![Tests](https://github.com/plumberphp/plumber/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/plumberphp/plumber/actions/workflows/tests.yml)
[![Latest version](https://img.shields.io/packagist/v/plumberphp/database)](https://packagist.org/packages/plumberphp/database)
[![Total downloads](https://img.shields.io/packagist/dt/plumberphp/database)](https://packagist.org/packages/plumberphp/database/stats)
[![PHP version](https://img.shields.io/packagist/dependency-v/plumberphp/database/php)](https://packagist.org/packages/plumberphp/database)
[![License](https://img.shields.io/packagist/l/plumberphp/database)](LICENSE)

A thin PDO layer for PHP 8.5 where **expected outcomes are `Result` values** (a missing row, a constraint
violation) and **everything else throws** (bad SQL, a dead server). Built for
[Plumber PHP](https://github.com/plumberphp/plumber), usable anywhere: it depends on PDO and
[result-php](https://github.com/plumberphp/result-php) only.

```bash
composer require plumberphp/database
```

```php
use Plumber\{Database\Database, Database\Driver\Sqlite};

$db = new Database(new Sqlite()); // in memory; or Postgres / MySql, see below

// DDL can't violate a constraint: `(void)` says the result is ignored on purpose.
(void) $db->execute('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT NOT NULL UNIQUE)');

$added = $db->execute(
    <<<'SQL'
        INSERT INTO
          users (email)
        VALUES
          (?)
        SQL,
    ['ada@example.com'],
);
// Ok(1): the affected rows

$again = $db->execute(
    <<<'SQL'
        INSERT INTO
          users (email)
        VALUES
          (?)
        SQL,
    ['ada@example.com'],
);
// Err(ConstraintViolation): the email is taken, nothing was thrown

$user = $db->fetchOne(
    <<<'SQL'
        SELECT
          id,
          email
        FROM
          users
        WHERE 1=1
          AND id = :id
        SQL,
    ['id' => 99],
);
// Err(RowNotFound): no such user

$moved = $db->transaction(fn($db) => $db->execute(
    <<<'SQL'
        UPDATE
          users
        SET
          email = ?
        WHERE 1=1
          AND id = 1
        SQL,
    ['ada@example.org'],
));
// Ok(1): committed. An Err (or an exception) would have rolled it back.
```

A `Result` is `Ok(value)` or `Err(error)`, from [result-php](https://github.com/plumberphp/result-php).
Bad SQL, a wrong parameter or an unreachable server is not an outcome to handle: it throws.

On a server, read the connection from the environment. A missing or unusable variable throws an
`InvalidConfiguration` that names it, so a boot that can't go on says what to fix:

```php
use Plumber\{Database\Database, Database\Driver\Postgres}; // or MySql

$db = new Database(Postgres::fromEnvironment());
```

- **Drivers**: `MySql` (MySQL, MariaDB), `Postgres`, `Sqlite`. Any other PDO driver is one
  `DriverInterface` away: `connect(): PDO`, `isConnectionLost(PDOException): bool`, `tryLock()` and
  `unlock()`.
- **Production settings**: TLS with a verified server certificate when `DB_SSL_CA` is set. Without it,
  `fromEnvironment()` connects only to this machine (`localhost`, a loopback address, a PostgreSQL socket)
  and throws for any other host, unless `DB_SSLMODE=disable` names a network you trust. A 10-second
  connect timeout, and a password no dump, log or serialization shows.
- **Long-lived workers**: a lost connection (server restart, idle timeout) is dropped, so the next
  query reconnects instead of failing until the worker restarts. A statement that may have run is
  never sent twice. Session state (temporary tables, `SET` variables) stays on the connection between
  requests.
- **Typed parameters**: `[$id]` for `?`, `['id' => $id]` for `:id`. Ints, bools, nulls, floats (never
  rounded) and backed enums bind with their type; mixed keys, unknown names and other mistakes that would
  bind the wrong value throw before the query runs. `Row` reads them back: `string()`, `int()`, `bool()`,
  `float()`, `enum()`, `isNull()`.
- **Locks**: `$db->lock('nightly-report', fn($db) => ..., timeout: 5)` runs the work holding a named
  advisory lock (MySQL `GET_LOCK`, Postgres `pg_try_advisory_lock`, SQLite `flock`), or returns
  `Err(LockNotAcquired)`. The lock is released when the work ends, and with the connection if it dies.
- **Schema scripts**: `$db->script($schema)` runs a file of statements on the managed connection, an
  in-memory SQLite database too.
- **Configuration**: `fromEnvironment()` throws `InvalidConfiguration` naming the variable to fix, and
  refuses values that would inject DSN parameters or cut the DSN short (a NUL byte).

Documentation: [Plumber PHP → Database](https://plumberphp.dev/database/).

## Development

Development happens in the monorepo: clone [plumberphp/plumber](https://github.com/plumberphp/plumber) and run
`composer check` (validate, format, lint, analyze, test) from its root.

MIT licensed.

This is a read-only split of [plumberphp/plumber](https://github.com/plumberphp/plumber) (`packages/database`).
Issues and pull requests go there.

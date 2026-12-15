---
description: "plumberphp/database: MySQL, PostgreSQL and SQLite drivers, Result-based queries, transactions, reconnects in workers."
---

# Database

[`plumberphp/database`](https://github.com/plumberphp/plumber/tree/main/packages/database) is a thin layer
over PDO with two rules:

- An **expected outcome** is a `Result` value: a row that isn't there, a unique key that is already taken.
- Everything else **throws**: bad SQL, a wrong parameter, a server that can't be reached.

A `Result` is either `Ok(value)` or `Err(error)`; the [result-php](https://plumberphp.github.io/result-php/)
library provides it (see its [database recipe](https://plumberphp.github.io/result-php/recipes/database)).
The package depends on PDO and result-php only, so an app without a database doesn't carry it, and it
works without core.

```sh
composer require plumberphp/database
```

Where to go next, after the quick start and configuration below:
[Querying](/database/query), [Errors and defects](/database/errors),
[Transactions and locks](/database/transactions), worked examples ([reserving stock](/database/example),
[encrypting personal data](/database/encryption), [streaming a large feed](/database/feed)) and
[workers and production](/database/production).

## Quick start

This runs as it is: SQLite in memory needs no server. After the `composer require` above, save it as
`quick.php` and run `php quick.php`.

```php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use Plumber\{Database\Database, Database\Driver\Sqlite};

$db = new Database(new Sqlite()); // a private, in-memory database

// DDL can't violate a constraint: `(void)` says the result is ignored on purpose.
(void) $db->execute(<<<'SQL'
    CREATE TABLE users (
        id INTEGER PRIMARY KEY,
        name TEXT NOT NULL,
        email TEXT NOT NULL UNIQUE
    )
    SQL);

// expect() throws if this were an Err, and says why it can't be one.
$db
    ->execute(
        <<<'SQL'
            INSERT INTO
              users (name, email)
            VALUES
              (?, ?)
            SQL,
        ['Ada', 'ada@example.com'],
    )
    ->expect('The table is empty, so the email is free.');

echo $db->lastInsertId(), "\n"; // 1

// A row that exists, and one that doesn't: an Ok and an Err, nothing is thrown.
$found = $db->fetchOne(
    <<<'SQL'
        SELECT
          name
        FROM
          users
        WHERE 1=1
          AND id = ?
        SQL,
    [1],
);
echo $found->map(static fn($row): string => $row->string('name'))->unwrapOr('nobody'), "\n"; // Ada

$missing = $db->fetchOne(
    <<<'SQL'
        SELECT
          name
        FROM
          users
        WHERE 1=1
          AND id = ?
        SQL,
    [99],
);
var_dump($missing->isErr()); // bool(true): Err(RowNotFound)

// A row the table refuses: an Err(ConstraintViolation) too.
$again = $db->execute(
    <<<'SQL'
        INSERT INTO
          users (name, email)
        VALUES
          (?, ?)
        SQL,
    ['Ada 2', 'ada@example.com'],
);

if ($again->isErr()) {
    $violation = $again->unwrapErr();
    echo $violation->sqlState, "\n"; // 23000
    echo $violation->message, "\n";  // SQLSTATE[23000]: ... UNIQUE constraint failed: users.email
}
```

## Configure

`Database` talks to the server through a **driver**: the class that knows how to open the connection to
one kind of server. Bind the `Database` once in the composition root. Repositories ask for
`DatabaseInterface` and never learn which server it is.

<MagicMove set="drivers" label="Configuring a database driver" />

| Driver | Server | PHP extension | Notes |
| --- | --- | --- | --- |
| `Driver\MySql` | MySQL, MariaDB | `pdo_mysql` | `fromEnvironment()` reads `DB_HOST`, `DB_PORT` (3306), `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `DB_CHARSET` (`utf8mb4`), `DB_SSL_CA` |
| `Driver\Postgres` | PostgreSQL | `pdo_pgsql` | the same variables without `DB_CHARSET`, port 5432, plus `DB_SSLMODE`; `lastInsertId()` needs no sequence name |
| `Driver\Sqlite` | SQLite | `pdo_sqlite` | `new Sqlite('/path/app.db')`, or `new Sqlite()` in memory for tests; foreign keys enforced |

The environment each driver reads, next to a Compose service that provides it:

::: code-group

```dotenv [MySQL / MariaDB]
DB_HOST=db
DB_PORT=3306
DB_DATABASE=app
DB_USERNAME=app
DB_PASSWORD=secret
DB_CHARSET=utf8mb4
DB_SSL_CA=/etc/ssl/certs/db-ca.pem # TLS, server certificate verified; unset: no TLS
# compose.yaml: image: mariadb:11.8, MARIADB_DATABASE / MARIADB_USER / MARIADB_PASSWORD
```

```dotenv [PostgreSQL]
DB_HOST=db
DB_PORT=5432
DB_DATABASE=app
DB_USERNAME=app
DB_PASSWORD=secret
DB_SSLMODE=verify-full             # unset: verify-full with DB_SSL_CA, else libpq's PGSSLMODE, else prefer
DB_SSL_CA=/etc/ssl/certs/db-ca.pem # sslrootcert, the CA bundle
# compose.yaml: image: postgres:17-alpine, POSTGRES_DB / POSTGRES_USER / POSTGRES_PASSWORD
```

```php [SQLite]
// No server and no variables: a path, or nothing for a private in-memory database.
new Database(new Sqlite('/var/lib/app/app.db'));
new Database(new Sqlite()); // tests
```

:::

### Missing or invalid settings

`fromEnvironment()` never throws. It returns an `Err` that says what to fix:

- `Err(MissingSetting)` for an unset variable;
- `Err(InvalidSetting)` for one it can't use: a port outside 1 to 65535, or a character that would add a
  connection parameter or cut the DSN short, such as a NUL byte (see [Security](/reference/security#database)).

Both carry a `$message` ("Set the `DB_PASSWORD` environment variable.") that never quotes the value, so
a boot that can't go on throws it as it is, as the examples above do. The constructors throw
`InvalidArgumentException` for the same characters instead: a value written in code is a defect, not
configuration.

```php
$env = ['DB_DATABASE' => 'app', 'DB_USERNAME' => 'app']; // no DB_PASSWORD

$driver = MySql::fromEnvironment($env);

echo $driver->unwrapErr()->message; // Set the DB_PASSWORD environment variable.
```

### TLS

`DB_SSL_CA` is the path to the CA bundle that signed the server's certificate. Set, it turns TLS on and
verifies the certificate. Unset, MySQL connects without TLS and PostgreSQL leaves the choice to libpq. An
empty `DB_SSL_CA` or `DB_SSLMODE` counts as unset.

On PostgreSQL, `DB_SSLMODE` is one of `disable`, `allow`, `prefer`, `require`, `verify-ca`, `verify-full`
(the `SslMode` enum's values):

- `DB_SSL_CA` without a `DB_SSLMODE` means `verify-full`. libpq reads the bundle only for `verify-ca` and
  `verify-full`, so under its default (`prefer`) a bundle would look configured and check nothing.
- A mode of your own is kept, even `prefer`.
- With neither, libpq decides: `PGSSLMODE`, else `prefer`.

The constructor's `sslRootCert:` argument follows the same rules.

### Constructors and PDO options

Each driver takes its settings as constructor arguments too:

```php
use Plumber\{Database\Driver\MySql, Database\Driver\Postgres, Database\Enum\SslMode};

new Postgres(
    'app',
    'user',
    $password,
    host: 'db',
    sslMode: SslMode::VerifyFull,
    sslRootCert: '/etc/ssl/certs/db-ca.pem',
);

new MySql('app', 'user', $password, host: 'db', sslCa: '/etc/ssl/certs/db-ca.pem');
```

PDO attributes go in `options` and are merged over `Database::PDO_DEFAULTS`: native prepared statements
(no emulation), associative fetches and numbers that stay numbers. Exceptions are always on.

- `MySql` and `Postgres` also default `PDO::ATTR_TIMEOUT` to a 10-second connect timeout, and
  `$driver->attributes` shows exactly what their `connect()` passes to PDO. `Sqlite` has neither: there
  `PDO::ATTR_TIMEOUT` is how long a statement waits for another connection's write, except in a
  transaction that read first ([it fails at once](/database/transactions#deadlocks-serialization-failures-and-a-busy-sqlite-file)).
- `MySql` turns on `Pdo\Mysql::ATTR_FOUND_ROWS`, so `execute()` counts the rows an `UPDATE` matched, as
  PostgreSQL and SQLite do, not only the ones it changed (MySQL's own default). Set it to `false` in
  `options` to count changed rows.
- The password is held in a `SensitiveParameterValue`: dumping, logging or serializing a driver never shows it.

The connection opens lazily, on the first query. `$db->isConnected` says whether it is open, and
`connect()` opens it early. `disconnect()` closes it, and the next query connects again. Inside
`transaction()` or `lock()` it throws `LogicException`: the rest of the work would run on a new connection,
outside the transaction or without the lock.

`reset()` is for the end of a request in a worker: it rolls back a transaction the app left open and clears the
session state the driver can (PostgreSQL's `SET`s, for one). See
[resetting between requests](/database/production#resetting-between-requests).

### Your own driver

Any PDO driver works. Implement the five methods of `DriverInterface`:

- `connect()`: how to open the PDO connection;
- `isConnectionLost()`: whether an exception means the connection died (return `false` if the server can't
  lose one);
- `isParameterMismatch()`: whether an exception is this server's own signal that the parameters don't fit the
  placeholders, which `Database` reports as an `InvalidArgumentException`. The standard `HY093` is already
  recognised, so report only the server-specific variant (PostgreSQL's `08P01`, SQLite's `SQLITE_RANGE`);
  return `false` if the server has none;
- `tryLock()` and `unlock()`: the advisory lock behind [`lock()`](/database/transactions#locks), which ends with the connection.

Optionally, implement `ResettableDriverInterface` as well: its `reset(PDO $pdo)` is what `Database::reset()` runs
after it rolls back, in as few round trips as the server allows, without dropping the prepared statements. A
driver without it only gets the rollback.

The last step of the example above is a complete SQL Server driver. It has no locks, so its `tryLock()`
throws. It is not tested against pdo_sqlsrv: check it against your server.

`Database` decides the rest itself, whatever the driver:

- it turns on `PDO::ERRMODE_EXCEPTION` after `connect()`;
- transactions use PDO's `beginTransaction()`, `commit()` and `rollBack()`;
- a `PDOException` whose code is a SQLSTATE of class `23` is a `ConstraintViolation`. A PDO driver whose
  codes aren't SQLSTATEs throws on a violation instead of returning an `Err`;
- `Database::PDO_DEFAULTS` is a starting point: merge your options over it, as the built-in drivers do.

`isConnectionLost()` decides whether a worker [reconnects](/database/production#long-lived-workers) or keeps failing. Take the
codes from your driver's real errors: kill the connection on a test server (`KILL`,
`pg_terminate_backend()`, a restart) and look at `$e->errorInfo`.

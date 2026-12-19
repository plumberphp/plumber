---
description: "plumberphp/database: a thin PDO layer with MySQL, PostgreSQL and SQLite drivers, Result-based queries, and what to set up for workers and production."
---

# Database

[`plumberphp/database`](https://github.com/plumberphp/plumber/tree/main/packages/database) is a thin layer over PDO
with two rules. An **expected failure** comes back as an `Err`: a row that isn't there, a unique key already taken.
Everything else, a **defect**, throws: bad SQL, a wrong parameter, an unreachable server. A `Result` is `Ok(value)` or
`Err(error)`, from [result-php](https://plumberphp.github.io/result-php/). The package needs PDO and result-php only,
not core.

```sh
composer require plumberphp/database
```

## Quick start

SQLite in memory needs no server. Put `require __DIR__ . '/vendor/autoload.php';` on top and run it:

```php
use Plumber\Database\{Database, Driver\Sqlite, ValueObject\Row};

$db = new Database(new Sqlite()); // a private, in-memory database
$db->script('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT NOT NULL UNIQUE)');

$insert = <<<'SQL'
    INSERT INTO
      users (email)
    VALUES
      (?)
    SQL;

$db->execute($insert, ['ada@example.com'])->expect('The table is empty, so the email is free.');
$again = $db->execute($insert, ['ada@example.com']); // Err(ConstraintViolation), nothing thrown
echo $again->unwrapErr()->sqlState, "\n"; // 23000
```

```php
$select = <<<'SQL'
    SELECT
      email
    FROM
      users
    WHERE 1=1
      AND id = ?
    SQL;

$found = $db->fetchOne($select, [1]);
echo $found->map(static fn(Row $row): string => $row->string('email'))->unwrapOr('nobody'), "\n"; // ada@example.com
var_dump($db->fetchOne($select, [99])->isErr()); // bool(true): Err(RowNotFound), nothing thrown
```

Next: [Queries](/database/query), for parameters, rows and failures.

## Configure

Bind `Database` once in `bootstrap.php`; repositories ask for `DatabaseInterface` and never learn which driver is
behind it.

<MagicMove set="drivers" label="Configuring a database driver" />

| Driver | PHP extension | `fromEnvironment()` reads |
| --- | --- | --- |
| `Driver\MySql` (MySQL, MariaDB) | `ext-pdo_mysql` | `DB_HOST`, `DB_PORT` (3306), `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `DB_CHARSET`, `DB_SSL_CA`, `DB_SSLMODE` |
| `Driver\Postgres` | `ext-pdo_pgsql` | the same without `DB_CHARSET`, port 5432 |
| `Driver\Sqlite` | `ext-pdo_sqlite` | `DB_PATH`; `new Sqlite()` is in memory, for tests |

A required variable left unset, or one it can't use, throws `Exception\InvalidConfiguration` naming it, never its
value ([Security](/reference/security#database)). Constructors take the same settings as arguments; PDO attributes go
in `options`, merged over `Database::PDO_DEFAULTS`. The connection opens on the first query.

### TLS

`DB_SSL_CA` is the CA bundle that signed the server's certificate: set, it turns TLS on and verifies the certificate
(PostgreSQL uses `verify-full` unless `DB_SSLMODE` names another mode). Without it, `fromEnvironment()` connects only
to this machine: `localhost`, a loopback address (`127.0.0.1`, `::1`) or, on PostgreSQL, a socket directory. Any other
`DB_HOST` throws an `InvalidConfiguration` naming `DB_SSL_CA`: MySQL would send queries and the password in plain
text, and PostgreSQL would accept any certificate (libpq's `prefer`). So does a `PGHOSTADDR` off this machine, or any
`PGSERVICE`, in the process environment: libpq connects where they say, whatever `DB_HOST` is.

On a network you trust, such as a Compose network, set `DB_SSLMODE=disable` instead. `DB_SSLMODE` is libpq's
`sslmode` on PostgreSQL (its own `PGSSLMODE` doesn't count here), and `disable` or `verify` (which needs `DB_SSL_CA`)
on MySQL. A mode you set is kept, but `disable` next to `DB_SSL_CA` throws: it would ignore the bundle. The
constructors don't check the host: without `sslCa`, `new MySql(…)` connects in plain text, and without `sslMode` or
`sslRootCert`, `new Postgres(…)` leaves the choice to libpq.

### Your own driver

Implement `DriverInterface`: `connect()`, `isConnectionLost()`, `isParameterMismatch()`, `tryLock()` and `unlock()`.
The last step above is a complete one. Take the codes for `isConnectionLost()` from your driver's real errors, and add
`ResettableDriverInterface` to clear session state in `reset()`.

## Workers and production

A [FrankenPHP worker](/guide/worker-mode) builds `Database` once, so its connection lives across requests.

**A dropped connection is replaced.** After `wait_timeout` or a restart, `Database` reconnects, retrying a statement
that failed to prepare but never one that may have run: that one fails (on PostgreSQL, which prepares on the first
execute, it always does) and the next reconnects. Inside `transaction()` or `lock()` nothing is replaced until the
work returns: don't `catch (PDOException)` there to carry on.

<ArchifyDiagram name="database-reconnect" title="How a query survives a lost connection" :height="780" />

**Session state outlives the request.** `reset()` rolls back a transaction left open, keeping the connection and its
prepared statements. On PostgreSQL it also clears every `SET`, `SET ROLE`, session advisory locks and `LISTEN`.
Temporary tables stay on every driver, and so do MySQL's user variables: `disconnect()` gives a new session. Call
`reset()` from an outermost middleware, as the example app does:

<<< @/examples/app/src/Http/Middleware/ResetDatabase.php{php}

The `finally` runs before the emitter sends the response, so read `Rows` into the body before returning.

### Production checklist

- **TLS.** Set `DB_SSL_CA` for a database on another machine. `fromEnvironment()` refuses one without it unless
  `DB_SSLMODE=disable` says the network is trusted; a driver you construct doesn't check.
- **Credentials** come from the environment. The runtime user gets only the statements the app runs; migrations run
  as another user (the package runs none).
- **Timeouts.** Connecting gives up after 10 seconds (`PDO::ATTR_TIMEOUT`). Bound statements on the server:
  `ALTER ROLE app SET statement_timeout = '5s'` (PostgreSQL), `max_execution_time` (MySQL).
- **Bounded results.** pdo_mysql and pdo_pgsql receive the whole result when the statement runs: `LIMIT` every list.
- **Poolers.** Behind PgBouncer in transaction mode, enable `max_prepared_statements` or set
  `PDO::ATTR_EMULATE_PREPARES => true`.
- **Errors are for logs.** A `ConstraintViolation` message quotes the offending value: map it to your own error.
- **Time.** Bind instants in UTC. **SQLite files:** run `PRAGMA journal_mode = WAL` once.

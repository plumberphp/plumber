---
description: "plumberphp/database: MySQL, PostgreSQL and SQLite drivers, Result-based queries, transactions, reconnects in workers."
---

# Database

[`plumberphp/database`](https://github.com/plumberphp/plumber/tree/main/packages/database) follows the
[result-php database recipe](https://nandordudas.github.io/result-php/recipes/database): a thin PDO
wrapper where **expected outcomes are `Result` values** (a missing row, a constraint violation) and
**everything else throws** (bad SQL, a dead server). It is a package of its own, so an app without a
database doesn't carry it, and it depends on PDO and result-php only: core isn't needed.

```sh
composer require plumberphp/database
```

## Configure

`Database` talks to the server through a driver. Bind it once in the composition root; repositories ask
for `DatabaseInterface` and never learn which server it is.

<MagicMove set="drivers" label="Configuring a database driver" />

| Driver | Server | PHP extension | Notes |
| --- | --- | --- | --- |
| `Driver\MySql` | MySQL, MariaDB | `pdo_mysql` | `fromEnvironment()` reads `DB_HOST`, `DB_PORT` (3306), `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `DB_CHARSET` (`utf8mb4`) |
| `Driver\Postgres` | PostgreSQL | `pdo_pgsql` | same variables but `DB_CHARSET`, port 5432; `lastInsertId()` needs no sequence name |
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
# compose.yaml: image: mariadb:11.8, MARIADB_DATABASE / MARIADB_USER / MARIADB_PASSWORD
```

```dotenv [PostgreSQL]
DB_HOST=db
DB_PORT=5432
DB_DATABASE=app
DB_USERNAME=app
DB_PASSWORD=secret
# compose.yaml: image: postgres:17-alpine, POSTGRES_DB / POSTGRES_USER / POSTGRES_PASSWORD
```

```php [SQLite]
// No server and no variables: a path, or nothing for a private in-memory database.
new Database(new Sqlite('/var/lib/app/app.db'));
new Database(new Sqlite()); // tests
```

:::

`fromEnvironment()` returns `Err(MissingSetting)` for an unset variable and `Err(InvalidSetting)` for
one it can't use: a port that isn't 1–65535, or a character that would add a connection parameter
(see [Security](/reference/security#database)). The constructors throw `InvalidArgumentException` for
the latter instead: values in code are a defect, not configuration.

Each driver takes its parameters in the constructor too (`new Postgres('app', 'user', $password, host: 'db')`),
with PDO attributes in `options`, merged over `Database::PDO_DEFAULTS`: native prepared statements (no
emulation), associative fetches and no stringified numbers. Exceptions are always on. The connection
opens lazily, on the first query.

### Your own driver

Any PDO driver works: implement `DriverInterface`'s two methods, how to connect and how to recognise a
lost connection (return `false` if the server can't lose one). The last step above is a complete SQL
Server driver. `isConnectionLost()` decides whether a worker [reconnects](#long-lived-workers) or keeps
failing, so take the codes from your driver's real errors: kill the connection on a test server
(`KILL`, `pg_terminate_backend()`, a restart) and look at `$e->errorInfo`.

## Query

```php
// Ok(Row) or Err(RowNotFound)
$user = $db->fetchOne('SELECT id, name FROM users WHERE id = ?', [$id]);

// list<Row>
$rows = $db->fetchAll('SELECT id, name FROM users WHERE id > ? ORDER BY id LIMIT 50', [$after]);

// Ok(affected rows) or Err(ConstraintViolation)
$db->execute('INSERT INTO users (name, email) VALUES (?, ?)', [$name, $email])
    ->map(fn(int $rows): string => $db->lastInsertId());

// streaming
$rows = $db->query('SELECT * FROM events');
while (($row = $rows->next()) !== null) { /* ... */ }
$rows->close();
```

### Parameters

Pass values separately, never interpolated into the SQL: a list for `?` placeholders, or keyed by name
for `:name` ones (the colon is optional). Positional reads well for one or two obvious values; from three
on, names survive a reordered column list.

```php
$db->fetchOne('SELECT id FROM users WHERE email = ?', [$email]);

$db->execute('UPDATE users SET name = :name, email = :email WHERE id = :id', [
    'name' => $user->name,
    'email' => $user->email,
    'id' => $user->id,
]);
```

Each value is bound with its type: an `int` as an integer, a `bool` as a boolean (`1`/`0` on MySQL and
SQLite), `null` as `NULL`, a `float` as its exact shortest form (`0.30000000000000004`, never rounded),
a `string` as text, and a backed enum as its value (`['status' => Status::Paid]`). Anything else (an
array, a `DateTimeImmutable`: format it yourself, `NAN`, `INF`) throws `InvalidArgumentException`.

Parameters that could bind the wrong value throw `InvalidArgumentException` before the query runs, and
Mago or PHPStan flag most of them before that:

- list and named keys mixed (`['a' => 1, 2]`): PDO would silently shift the values;
- a name that can't be a placeholder (`'user-id'`), or one given twice (`'id'` and `':id'`);
- a value without a placeholder, or (MySQL, PostgreSQL) a placeholder without a value. The message names
  the statement and the parameters given; the driver's exception is the previous one.

SQLite binds a placeholder left without a value as `NULL` instead of failing, so a test on SQLite won't
catch that one. Don't repeat a name in one statement either: SQLite allows it, MySQL and PostgreSQL with
native prepares don't.

### Reading rows

`Row`'s getters return the column's type or throw `LogicException` (a schema mismatch is a bug, not an
`Err`): `string()`, `int()`, `float()` (an int column too), `bool()` (a boolean, or `0`/`1`),
`enum($column, Status::class)`. `NUMERIC`/`DECIMAL` arrive as strings to keep their precision: read them
with `string()`. For a nullable column, ask first:

```php
$nickname = $row->isNull('nickname') ? null : $row->string('nickname');
```

A repository turns these into domain results:

```php
public function add(NewUser $user, DateTimeImmutable $createdAt): Result
{
    return $this->db
        ->execute('INSERT INTO users (name, email, created_at) VALUES (?, ?, ?)', [
            $user->name,
            $user->email,
            $createdAt->format('Y-m-d H:i:s'),
        ])
        ->map(fn(): User => new User((int) $this->db->lastInsertId(), $user->name, $user->email, $createdAt))
        ->mapErr(static fn(ConstraintViolation $_): EmailTaken => new EmailTaken($user->email));
}
```

## Transactions

```php
$result = $db->transaction(static fn(DatabaseInterface $db): Result =>
    $db->execute('UPDATE accounts SET balance = balance - ? WHERE id = ?', [$amount, $from])
        ->andThen(fn() => $db->execute('UPDATE accounts SET balance = balance + ? WHERE id = ?', [$amount, $to])),
);
```

Only an `Ok` commits. An `Err` rolls back and is returned; an exception rolls back and propagates.
Nested transactions are refused. If the connection dies mid-transaction, the rollback failure doesn't
hide the exception your work threw.

<ArchifyDiagram name="database-transaction" title="Life of Database::transaction()" :height="740" />

## Locks

`lock()` runs work holding a named advisory lock, a mutex across processes and servers (MySQL
`GET_LOCK`, PostgreSQL `pg_try_advisory_lock`, SQLite `flock`): a scheduled job that must not run twice
at once.

```php
$result = $db->lock('nightly-report', static fn(DatabaseInterface $db): Result => $db->transaction(
    static fn(DatabaseInterface $db): Result => /* ... */,
), timeout: 5);
```

It waits up to `timeout` seconds (`0`, the default, tries once), then returns `Err(LockNotAcquired)`
without running the work. The lock is released when the work returns or throws, and when the connection
dies. Taking a lock the connection already holds throws. Put a transaction inside the lock, as above, so
the lock is held until after the commit.

## Long-lived workers

A FrankenPHP worker keeps its connection across requests. When the server drops it (`wait_timeout`,
a restart), the next statement fails with "server has gone away". On any lost connection, as the driver
recognises it (MySQL errors 2006, 2013 and 4031; PostgreSQL's "server closed the connection
unexpectedly" and SQLSTATE `57P01`–`57P03`, `57P05`; SQLSTATE class `08` for both), `Database` drops
it, so the next query reconnects instead of failing until the worker restarts. It retries **only the
prepare**, once: with server-side prepares (the default) that is the first round trip on a dead
connection, and a statement that never prepared never ran. A statement that fails while executing may
have run before the connection died, so it is never sent again, and **nothing is retried inside a
transaction**, whose earlier statements died with the connection.

Inside `transaction()` or `lock()` the lost connection is not replaced until the work returns: a
work that catches the failure and queries again fails the same way, rather than writing on a new
connection, outside the transaction or without the lock. The dead connection is dropped when the
transaction or the lock ends, and the next query reconnects.

<ArchifyDiagram name="database-reconnect" title="How a query survives a lost connection" :height="780" />

On PostgreSQL the prepare costs no round trip (pdo_pgsql sends it with the first execute), so the
statement that finds the connection dead throws, and the one after it reconnects. Keep the server's
idle timeouts (`idle_session_timeout`, a pooler's) above the worker's quietest stretch.

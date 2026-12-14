---
description: "Reconnects in long-lived workers, and a checklist before production."
---

# Workers and production

## Long-lived workers

A **worker** (a [FrankenPHP worker](/guide/runtimes), for one) boots the app once and serves many requests.
The `Database` is built once, so its connection lives across requests. That has three consequences.

### A dropped connection is replaced

When the server drops the connection (`wait_timeout`, a restart), the next statement fails with "server has
gone away". `Database` recognises a lost connection through the driver:

- MySQL errors 2006, 2013 and 4031;
- PostgreSQL's "server closed the connection unexpectedly" and SQLSTATE `57P01`-`57P03`, `57P05`;
- SQLSTATE class `08` for both.

It drops the connection, so the next query reconnects instead of failing until the worker restarts.

It retries **only the prepare**, once. With server-side prepares (the default) the prepare is the first
round trip on a dead connection, and a statement that never prepared never ran. A statement that fails
while executing may have run before the connection died, so it is never sent again.

<ArchifyDiagram name="database-reconnect" title="How a query survives a lost connection" :height="780" />

On PostgreSQL the prepare costs no round trip (pdo_pgsql sends it with the first execute), so the
statement that finds the connection dead throws, and the one after it reconnects. Keep the server's idle
timeouts (`idle_session_timeout`, a pooler's) above the worker's quietest stretch.

A query that ran in the last 5 seconds skips the prepare: `Database` keeps up to 32 prepared statements, by
SQL text alone (never a value, never longer than 4 096 bytes), and runs them again instead of preparing the
same SQL on every call. Preparing is a round trip of its own (PostgreSQL's pdo_pgsql also deallocates the
statement in another), so a repeated query saves it. The cache goes with the
connection, and after 5 seconds without a query, which is where a server's idle timeout drops a connection and
the prepare reconnects as above. The price: a connection that dies *within* those 5 seconds (a server killed
mid-burst) fails the one statement that finds it, as it does on PostgreSQL, and the next query reconnects.
A statement that fails is forgotten, and PostgreSQL's "cached plan must not change result type" (a migration
changed a table under a running worker) is prepared again outside a transaction. Inside one, a statement that
returns rows is always prepared anew, since that error would abort the transaction. An idle statement holds none
of the values it was last run with.

### Nothing is replaced inside a transaction or a lock

**Nothing is retried inside a transaction**, whose earlier statements died with the connection. Inside
`transaction()` or `lock()` the lost connection is not replaced until the work returns: a work that
catches the failure and queries again fails the same way, rather than writing on a new connection, outside
the transaction or without the lock. The dead connection is dropped when the transaction or the lock ends,
and the next query reconnects. A lock taken inside a transaction whose release fails (the connection died,
or Postgres aborted the transaction) is the same: the connection stays until the outermost transaction or
lock ends, then is dropped, which also releases the lock.

So don't wrap a statement in `try { … } catch (PDOException) { … }` inside the work to carry on: let it
propagate, and the request fails once instead of half-writing.

### Session state outlives the request

The connection is shared by every request the worker serves, so what a request leaves on it is still there
for the next one: temporary tables, user variables (`SET @n = 1`), `SET search_path`, `SET time_zone`.

```php
$db = new Database(new Sqlite()); // built once at boot, as in a worker

// request 1
(void) $db->execute('CREATE TEMP TABLE cart (item TEXT)');
(void) $db->execute(<<<'SQL'
    INSERT INTO
      cart
    VALUES
      ('book')
    SQL);

// request 2, same worker: the table, and the row, are still there
count($db->fetchAll(<<<'SQL'
    SELECT
      *
    FROM
      cart
    SQL)); // 1
```

It also works the other way. A reconnect starts a fresh session, so state set once at boot is lost the
first time the connection drops:

```php
$db->disconnect(); // what a lost connection does to the next query

$db->fetchAll(<<<'SQL'
    SELECT
      *
    FROM
      cart
    SQL);
// PDOException: SQLSTATE[HY000]: General error: 1 no such table: cart
```

Two rules follow:

- Per-request state (a temp table, a setting) is created and removed by the same request, or not used.
- Per-connection state belongs in the driver, so every new connection gets it. For MySQL, put
  `Pdo\Mysql::ATTR_INIT_COMMAND => "SET time_zone = '+00:00'"` in `options`; for PostgreSQL, set it on the
  role (`ALTER ROLE app SET timezone = 'UTC'`).

## Production checklist

- **TLS.** Without it MySQL sends queries and the password in plain text, and PostgreSQL's default
  (`prefer`) encrypts without checking whose certificate it is. Set `DB_SSL_CA`: TLS with the server
  certificate verified, and on PostgreSQL its host name too (`verify-full`; `DB_SSLMODE=verify-ca` skips
  the host name). Both are tested against TLS-only servers: a certificate from another CA, or one naming
  another host, is refused ([run the tests locally](https://github.com/plumberphp/plumber/tree/main/packages/database/tests/Tls)).
- **Credentials** come from the environment or a secrets file, never from code. Give the runtime user
  only the statements the app runs; run migrations as another user that may change the schema. This
  package doesn't run migrations: use a tool of your choice as a deploy step.
- **Timeouts.** Connecting gives up after 10 seconds (`PDO::ATTR_TIMEOUT` in `options` to change it).
  Bound statements on the server, per user, so a runaway query can't hold a worker:
  `ALTER ROLE app SET statement_timeout = '5s'` (PostgreSQL), `max_execution_time` (MySQL, `SELECT` only).
- **Bounded results.** pdo_mysql and pdo_pgsql receive the whole result set when the statement runs,
  `query()` included: bound every list with `LIMIT` (keyset pagination: `WHERE id > :after ORDER BY id
  LIMIT 50`, as in [Reading rows](/database/query#reading-rows)), and give `fetchOne()` a `LIMIT 1` when the `WHERE` isn't
  on a unique key. For a MySQL export too large for memory, use a second `Database` with
  `Pdo\Mysql::ATTR_USE_BUFFERED_QUERY => false` in `options`: it streams, but runs nothing else until the
  set is read or closed.
- **Poolers.** Statements are prepared on the server. Behind PgBouncer in transaction mode, enable its
  `max_prepared_statements` (1.21+), or add `PDO::ATTR_EMULATE_PREPARES => true` to `options`.
- **Errors are for logs.** A `ConstraintViolation`'s message quotes the offending value and a
  `RowNotFound` carries the parameters: map them to errors of your own before answering
  ([Security](/reference/security#database)).
- **Time.** Bind instants in UTC (`$at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')`),
  and read them back the same way, so the server's or the session's time zone never shifts them.
- **SQLite files.** Run `PRAGMA journal_mode = WAL` once (it is stored in the file): readers then
  don't wait for a writer, which matters with several workers. `PDO::ATTR_TIMEOUT` is how long a write
  waits for another one, except in a transaction that read first: [retry it](/database/transactions#deadlocks-serialization-failures-and-a-busy-sqlite-file).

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
| `Driver\MySql` | MySQL, MariaDB | `pdo_mysql` | `fromEnvironment()` reads `DB_HOST`, `DB_PORT` (3306), `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `DB_CHARSET` (`utf8mb4`), `DB_SSL_CA` |
| `Driver\Postgres` | PostgreSQL | `pdo_pgsql` | same variables but `DB_CHARSET`, port 5432, plus `DB_SSLMODE`; `lastInsertId()` needs no sequence name |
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

`fromEnvironment()` returns `Err(MissingSetting)` for an unset variable and `Err(InvalidSetting)` for
one it can't use: a port that isn't 1–65535, or a character that would add a connection parameter or cut
the DSN short, a NUL byte (see [Security](/reference/security#database)). Both carry a `$message` that
says what to fix ("Set the `DB_USERNAME` environment variable.") and never quotes the value, so a boot
that can't go on throws it as it is. The constructors throw `InvalidArgumentException` for the latter
instead: values in code are a defect, not configuration.

`DB_SSLMODE` is one of `disable`, `allow`, `prefer`, `require`, `verify-ca`, `verify-full` (the
`SslMode` enum's values). An empty `DB_SSL_CA` or `DB_SSLMODE` counts as unset. On PostgreSQL a
`DB_SSL_CA` without a `DB_SSLMODE` means `verify-full`, as on MySQL the CA bundle verifies the server:
libpq reads it only for `verify-ca` and `verify-full`, so under its default (`prefer`) it would look
configured and check nothing. A mode of your own is kept, even `prefer`; with no CA bundle either,
libpq decides (`PGSSLMODE`, else `prefer`). The same goes for `new Postgres(…, sslRootCert: '…')`.

Each driver takes its parameters in the constructor too (`new Postgres('app', 'user', $password, host:
'db', sslMode: SslMode::VerifyFull, sslRootCert: '/etc/ssl/certs/db-ca.pem')`, `new MySql(…, sslCa:
'…')`), with PDO attributes in `options`, merged over `Database::PDO_DEFAULTS`: native prepared
statements (no emulation), associative fetches and no stringified numbers. Exceptions are always on.
`MySql` and `Postgres` also default `PDO::ATTR_TIMEOUT` to a 10-second connect timeout, and
`$driver->attributes` shows what their `connect()` passes to PDO; `Sqlite` has neither (its
`PDO::ATTR_TIMEOUT` is how long a write waits for a lock). `MySql` also turns on
`Pdo\Mysql::ATTR_FOUND_ROWS`, so that `execute()` counts the rows an `UPDATE` matched, as PostgreSQL and
SQLite do, not only the ones it changed (MySQL's own default); set it to `false` in `options` to count
changed rows. The connection opens lazily, on the first query, and `disconnect()` closes it: the next
query connects again. Inside `transaction()` it throws `LogicException`, as the rest of the work would
run on a new connection, outside the transaction. The password is held in a `SensitiveParameterValue`:
dumping, logging or serializing a driver never shows it.

### Your own driver

Any PDO driver works: implement `DriverInterface`'s four methods: how to connect, how to recognise a
lost connection (return `false` if the server can't lose one), and `tryLock()` / `unlock()` for
[`lock()`](#locks), an advisory lock that ends with the connection. The last step above is a complete SQL
Server driver; it has no locks, so its `tryLock()` throws. `isConnectionLost()` decides whether a worker [reconnects](#long-lived-workers) or keeps
failing, so take the codes from your driver's real errors: kill the connection on a test server
(`KILL`, `pg_terminate_backend()`, a restart) and look at `$e->errorInfo`.

## Query

| Method | Returns | Use it for |
| --- | --- | --- |
| `fetchOne($sql, $params)` | `Result<Row, RowNotFound>` | one row that may be missing |
| `fetchAll($sql, $params)` | `list<Row>` | a page of rows; none is an empty list, not an error |
| `query($sql, $params)` | `RowsInterface` (`foreach`, `next()`, `all()`, `close()`) | rows one at a time |
| `execute($sql, $params)` | `Result<int, ConstraintViolation>`, the affected rows | `INSERT`, `UPDATE`, `DELETE`, DDL |
| `lastInsertId()` | `string` | the id the last `INSERT` generated |

An `UPDATE` counts the rows it matched on every driver, changed or not: renaming a user to the name they
already have still returns `1`, and only an id that doesn't exist returns `0`.

Every one is `#[\NoDiscard]`. For a statement that can't violate a constraint (DDL in a migration or a
test), say so with `(void) $db->execute(…)`, or `->expect('why it can\'t fail')` to turn the impossible
`Err` into an exception.

### Writing SQL

Write SQL as a nowdoc, `<<<'SQL'`: the quotes turn interpolation off, so a `$variable` can't end up in
the statement even by accident, and editors highlight the SQL inside. Values go in `$params`, never in
the string.

```php
$row = $db->fetchOne(
    <<<'SQL'
        SELECT id, name, email, status, nickname
        FROM users
        WHERE email = :email
        LIMIT 1
        SQL,
    ['email' => $email],
);
```

A heredoc (`<<<SQL`, no quotes) interpolates: don't use it for SQL. The closing `SQL` sets the
indentation stripped from every line; the layout above is the one Mago's formatter writes.

### Parameters

A list for `?` placeholders, or keyed by name for `:name` ones (the colon is optional). Positional reads
well for one or two obvious values; from three on, names survive a reordered column list.

```php
$db->fetchOne('SELECT id FROM users WHERE email = ?', [$email]);

$db->execute(
    <<<'SQL'
        UPDATE users
        SET name = :name, email = :email
        WHERE id = :id
        SQL,
    ['name' => $user->name, 'email' => $user->email, 'id' => $user->id],
);
```

Each value is bound with its type: an `int` as an integer, a `bool` as a boolean (`1`/`0` on MySQL and
SQLite), `null` as `NULL`, a `float` as its exact shortest form (`0.30000000000000004`, never rounded),
a `string` as text, and a backed enum as its value (`['status' => Status::Active]`). Anything else (an
array, a `DateTimeImmutable`: format it yourself, `NAN`, `INF`) throws `InvalidArgumentException`.

Parameters that could bind the wrong value throw `InvalidArgumentException` before the query runs, and
Mago or PHPStan flag most of them before that:

- list and named keys mixed (`['a' => 1, 2]`): PDO would silently shift the values;
- a list that isn't keyed 0, 1, 2… (`[1 => 'a', 2 => 'b']`, or what `array_filter()` leaves): wrap it in
  `array_values()`;
- a name that can't be a placeholder (`'user-id'`), or one given twice (`'id'` and `':id'`);
- a value without a placeholder, or (MySQL, PostgreSQL) a placeholder without a value. The message names
  the statement and the parameters given; the driver's exception is the previous one.

SQLite binds a placeholder left without a value as `NULL` instead of failing, so a test on SQLite won't
catch that one. Don't repeat a name in one statement either: MySQL and MariaDB with native prepares
reject it, PostgreSQL and SQLite allow it, so a query that repeats one isn't portable.

### Objects as parameters

`$params` takes an array, not an object, on purpose. The obvious shortcuts each bind the wrong thing:

- `jsonSerialize()` is the object's **API shape**: rename a JSON field (`email` → `emailAddress`) and
  the query breaks, or binds another column. It may also return nested arrays and objects.
- `get_object_vars()` takes **every** public property: a property the statement has no placeholder for
  throws, and a `DateTimeImmutable` property can't be bound.

Build the array where the SQL is, so placeholders and keys are read together. When a DTO feeds several
statements (an insert and an update), give it one explicit method:

```php
final readonly class NewUser
{
    public function __construct(
        public string $name,
        public string $email,
    ) {}

    /** @return array{name: string, email: string} */
    public function toParams(): array
    {
        return ['name' => $this->name, 'email' => $this->email];
    }
}

$db->execute(
    <<<'SQL'
        INSERT INTO users (name, email)
        VALUES (:name, :email)
        SQL,
    $user->toParams(),
);
```

### Reading rows

`Row`'s getters return the column's type or throw `LogicException` (a schema mismatch is a bug, not an
`Err`): `string()`, `int()`, `float()` (an int column too), `bool()` (a boolean, or `0`/`1`),
`enum($column, Status::class)`. `NUMERIC`/`DECIMAL` arrive as strings to keep their precision: read them
with `string()`. For a nullable column, ask first. A `Row` is keyed by column name, so two columns with
the same name (`u.id` and `t.id` in a join) leave only the last, with no error: alias them (`u.id AS
user_id, t.id AS team_id`). One static hydrator per entity keeps it in one place:

```php
private static function hydrate(Row $row): User
{
    return new User(
        $row->int('id'),
        $row->string('name'),
        $row->string('email'),
        $row->enum('status', Status::class),
        $row->isNull('nickname') ? null : $row->string('nickname'),
    );
}
```

A page of rows, and a bounded set read one row at a time (the `foreach` closes the set, even on `break`).
That builds one `Row` at a time, but pdo_mysql and pdo_pgsql have already received the whole set: see
[Bounded results](#production-checklist).

```php
$users = array_map(self::hydrate(...), $db->fetchAll(
    <<<'SQL'
        SELECT id, name, email, status, nickname
        FROM users
        WHERE status = :status AND id > :after
        ORDER BY id
        LIMIT 50
        SQL,
    ['status' => Status::Active, 'after' => $afterId],
));

foreach ($db->query('SELECT id, email FROM users ORDER BY id LIMIT 1000') as $row) {
    $mailer->send($row->string('email'));
}
```

### A repository

The repository is where database errors become the domain's own: callers see `UserNotFound` and
`EmailTaken`, never `RowNotFound` or a SQLSTATE.

```php
final readonly class PdoUserRepository implements UserRepositoryInterface
{
    public function __construct(
        private DatabaseInterface $db,
    ) {}

    /** @return Result<User, UserNotFound> */
    public function find(int $id): Result
    {
        return $this->db
            ->fetchOne(
                <<<'SQL'
                    SELECT id, name, email, status, nickname
                    FROM users
                    WHERE id = :id
                    SQL,
                ['id' => $id],
            )
            ->map(self::hydrate(...))
            ->mapErr(static fn(RowNotFound $_): UserNotFound => new UserNotFound($id));
    }

    /** @return Result<int, EmailTaken> the new user's id */
    public function add(NewUser $user): Result
    {
        return $this->db
            ->execute(
                <<<'SQL'
                    INSERT INTO users (name, email)
                    VALUES (:name, :email)
                    SQL,
                $user->toParams(),
            )
            ->map(fn(): int => (int) $this->db->lastInsertId())
            ->mapErr(static fn(ConstraintViolation $_): EmailTaken => new EmailTaken($user->email));
    }

    /** @return Result<null, UserNotFound> */
    public function rename(int $id, string $name): Result
    {
        $rows = $this->db
            ->execute('UPDATE users SET name = :name WHERE id = :id', ['name' => $name, 'id' => $id])
            ->expect('Renaming a user cannot violate a constraint.');

        return $rows === 1 ? ok(null) : err(new UserNotFound($id));
    }
}
```

`lastInsertId()` is portable: MySQL's `LAST_INSERT_ID()`, PostgreSQL's `LASTVAL()`, SQLite's rowid. Read
it right after an `INSERT` that affected a row. One that inserted nothing (`INSERT IGNORE`,
`ON CONFLICT DO NOTHING`) leaves an id it didn't insert (an earlier one, `0`, or a skipped sequence
value), so check the affected rows first (`->ensure(static fn(int $rows): bool => $rows === 1, …)`). An
`INSERT … RETURNING id` read with `fetchOne()` works too (PostgreSQL, SQLite 3.35+, MariaDB 10.5+), but
a constraint violation then throws instead of returning `Err(ConstraintViolation)`: only `execute()`
turns it into a value.

### Using Result

Every expected failure is a [result-php](https://nandordudas.github.io/result-php/) `Result`. A handful
of its methods cover data access; reach for the rest only when the code reads better for it.

| You want to | Write |
| --- | --- |
| turn the row into an entity | `->map(self::hydrate(...))` |
| turn the database error into a domain one | `->mapErr(static fn(RowNotFound $_): UserNotFound => …)` |
| run the next statement only if this one succeeded | `->andThen(static fn(): Result => $db->execute(…))` |
| fail an `Ok` that doesn't meet a condition | `->ensure(static fn(int $rows): bool => $rows === 1, static fn(): UserNotFound => …)` |
| recover from one error | `->catch(UserNotFound::class, static fn(): Result => ok(null))` |
| answer both outcomes (a handler) | `->match(ok: static fn(User $u) => …, err: static fn(UserNotFound $e) => …)` |
| assert an `Err` can't happen | `->expect('Deleting a user cannot violate a constraint.')` |
| branch on it | `if ($result->isErr()) { … $result->unwrapErr() … }` |

A controller then answers from the domain result, never from the database's:

```php
#[Route(Method::Get, '/users/{id:\d+}', name: 'users.show')]
public function show(int $id): User
{
    return $this->users->find($id)->unwrapOrElse(
        static fn(UserNotFound $e): never => throw new HttpException(404, "User {$e->id} not found."),
    );
}
```

## Transactions

Two statements chain with `andThen()`: the second runs only if the first returned `Ok`. A `CHECK
(balance >= 0)` makes an overdraft a constraint violation, which becomes the domain's error:

```php
$result = $db->transaction(static fn(DatabaseInterface $db): Result => $db
    ->execute(
        'UPDATE accounts SET balance = balance - :amount WHERE id = :id',
        ['amount' => $amount, 'id' => $from],
    )
    ->mapErr(static fn(ConstraintViolation $_): InsufficientFunds => new InsufficientFunds($from))
    ->andThen(static fn(): Result => $db->execute(
        'UPDATE accounts SET balance = balance + :amount WHERE id = :id',
        ['amount' => $amount, 'id' => $to],
    )));
```

From three steps on, or when a later step needs an earlier value, result-php's `gen()` reads top to
bottom: `yield from $result->bind()` gives the `Ok` value, or ends the work with the `Err` (which rolls
back).

```php
use function NandorDudas\Result\gen;

$result = $db->transaction(static fn(DatabaseInterface $db): Result => gen(
    static function () use ($db, $user, $teamId): Generator {
        $id = yield from $db
            ->execute('INSERT INTO users (name, email) VALUES (:name, :email)', $user->toParams())
            ->map(static fn(): int => (int) $db->lastInsertId())
            ->mapErr(static fn(ConstraintViolation $_): EmailTaken => new EmailTaken($user->email))
            ->bind();

        // a team id that doesn't exist breaks the foreign key: a ConstraintViolation too
        yield from $db
            ->execute(
                'INSERT INTO memberships (user_id, team_id) VALUES (:user, :team)',
                ['user' => $id, 'team' => $teamId],
            )
            ->mapErr(static fn(ConstraintViolation $_): TeamNotFound => new TeamNotFound($teamId))
            ->bind();

        return ok($id);
    },
));
```

Only an `Ok` commits. An `Err` rolls back and is returned; an exception rolls back and propagates. The
work must return a `Result` (a closure that forgets its `return` throws a `TypeError`, after the
rollback). Nested transactions are refused, and so is `disconnect()` inside the work. If the connection
dies mid-transaction, the rollback failure doesn't hide the exception your work threw. A failure of the
`COMMIT` itself (a deferred constraint, a dead connection) is not an `Err`: it throws the
`PDOException`, after the transaction is rolled back, or the connection dropped when it can't be.

On PostgreSQL a failed statement, a constraint violation too, aborts the transaction: nothing more runs in
it, and its `COMMIT` rolls everything back without an error. So return the `Err` (or `mapErr()` it into
your own) to roll back, and don't recover from it with `catch()` or `ok()` to carry on. If the work does,
`transaction()` throws the `PDOException` (SQLSTATE `25P02`, "current transaction is aborted") instead of
returning an `Ok` for data that was not stored. To carry on after a statement that may fail, avoid the
failure (`INSERT … ON CONFLICT DO NOTHING`) or wrap the statement in a `SAVEPOINT`, and `ROLLBACK TO
SAVEPOINT` when it fails; MariaDB, MySQL and SQLite only undo the failed statement.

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
  `query()` included: bound every list with `LIMIT` (keyset pagination, as in the example), and give
  `fetchOne()` a `LIMIT 1` when the `WHERE` isn't on a unique key. For a MySQL export too large for
  memory, use a second `Database` with `Pdo\Mysql::ATTR_USE_BUFFERED_QUERY => false` in `options`: it
  streams, but runs nothing else until the set is read or closed.
- **Poolers.** Statements are prepared on the server. Behind PgBouncer in transaction mode, enable its
  `max_prepared_statements` (1.21+), or add `PDO::ATTR_EMULATE_PREPARES => true` to `options`.
- **Errors are for logs.** A `ConstraintViolation`'s message quotes the offending value and a
  `RowNotFound` carries the parameters: map them to errors of your own before answering
  ([Security](/reference/security#database)).
- **Time.** Bind instants in UTC (`$at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')`),
  and read them back the same way, so the server's or the session's time zone never shifts them.
- **SQLite files.** Run `PRAGMA journal_mode = WAL` once (it is stored in the file): readers then
  don't wait for a writer, which matters with several workers. `PDO::ATTR_TIMEOUT` is how long a write
  waits for another one.

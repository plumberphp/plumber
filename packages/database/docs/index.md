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

## Quick start

This runs as it is: SQLite in memory needs no server. After the `composer require` above, save it as
`quick.php` and run `php quick.php`.

```php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use Plumber\Database\Database;
use Plumber\Database\Driver\Sqlite;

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
use Plumber\Database\Driver\MySql;
use Plumber\Database\Driver\Postgres;
use Plumber\Database\Enum\SslMode;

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
  transaction that read first ([it fails at once](#deadlocks-serialization-failures-and-a-busy-sqlite-file)).
- `MySql` turns on `Pdo\Mysql::ATTR_FOUND_ROWS`, so `execute()` counts the rows an `UPDATE` matched, as
  PostgreSQL and SQLite do, not only the ones it changed (MySQL's own default). Set it to `false` in
  `options` to count changed rows.
- The password is held in a `SensitiveParameterValue`: dumping, logging or serializing a driver never shows it.

The connection opens lazily, on the first query. `$db->isConnected` says whether it is open, and
`connect()` opens it early. `disconnect()` closes it, and the next query connects again. Inside
`transaction()` or `lock()` it throws `LogicException`: the rest of the work would run on a new connection,
outside the transaction or without the lock.

### Your own driver

Any PDO driver works. Implement the five methods of `DriverInterface`:

- `connect()`: how to open the PDO connection;
- `isConnectionLost()`: whether an exception means the connection died (return `false` if the server can't
  lose one);
- `isParameterMismatch()`: whether an exception is this server's own signal that the parameters don't fit the
  placeholders, which `Database` reports as an `InvalidArgumentException`. The standard `HY093` is already
  recognised, so report only the server-specific variant (PostgreSQL's `08P01`, SQLite's `SQLITE_RANGE`);
  return `false` if the server has none;
- `tryLock()` and `unlock()`: the advisory lock behind [`lock()`](#locks), which ends with the connection.

The last step of the example above is a complete SQL Server driver. It has no locks, so its `tryLock()`
throws. It is not tested against pdo_sqlsrv: check it against your server.

`Database` decides the rest itself, whatever the driver:

- it turns on `PDO::ERRMODE_EXCEPTION` after `connect()`;
- transactions use PDO's `beginTransaction()`, `commit()` and `rollBack()`;
- a `PDOException` whose code is a SQLSTATE of class `23` is a `ConstraintViolation`. A PDO driver whose
  codes aren't SQLSTATEs throws on a violation instead of returning an `Err`;
- `Database::PDO_DEFAULTS` is a starting point: merge your options over it, as the built-in drivers do.

`isConnectionLost()` decides whether a worker [reconnects](#long-lived-workers) or keeps failing. Take the
codes from your driver's real errors: kill the connection on a test server (`KILL`,
`pg_terminate_backend()`, a restart) and look at `$e->errorInfo`.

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

Each of these is `#[\NoDiscard]`: PHP warns when you ignore the result. For a statement that can't violate
a constraint (DDL in a migration or a test), say so with `(void) $db->execute(…)`, or turn the impossible
`Err` into an exception with `->expect('why it can\'t fail')`.

### Writing SQL

Write SQL as a nowdoc, `<<<'SQL'`. The quotes turn interpolation off, so a `$variable` can't end up in the
statement even by accident, and editors highlight the SQL inside. Values go in `$params`, never in the
string.

```php
$row = $db->fetchOne(
    <<<'SQL'
        SELECT
          id,
          name,
          email,
          status,
          nickname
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

A heredoc (`<<<SQL`, no quotes) interpolates: don't use it for SQL. The closing `SQL` sets the indentation
stripped from every line; the layout above is the one Mago's formatter writes.

**One statement per call.** A string with two statements runs only the first on SQLite, without an
error; MySQL and PostgreSQL refuse it (statements are prepared on the server). To load a schema file, in a
test for example, split it into statements, or run it with `PDO::exec()` on a connection of its own:
`$driver->connect()->exec($schema)`. That works for a SQLite file or a server, not for `:memory:`, which is
a private database per connection.

### Parameters

`$params` is a list for `?` placeholders, or an array keyed by name for `:name` ones (the colon in the key
is optional). Positional reads well for one or two obvious values; from three on, names survive a
reordered column list.

```php
$db->fetchOne(
    <<<'SQL'
        SELECT
          id
        FROM
          users
        WHERE 1=1
          AND email = ?
        SQL,
    [$email],
);

$db->execute(
    <<<'SQL'
        UPDATE
          users
        SET
          name = :name,
          email = :email
        WHERE 1=1
          AND id = :id
        SQL,
    ['name' => $user->name, 'email' => $user->email, 'id' => $user->id],
);
```

Each value is bound with its type:

| PHP value | Bound as |
| --- | --- |
| `int` | an integer |
| `bool` | a boolean (`1` / `0` on MySQL and SQLite) |
| `null` | `NULL` |
| `float` | its exact shortest form, never rounded: `0.1 + 0.2` binds `0.30000000000000004` |
| `string` | text |
| backed enum | its value: `['status' => Status::Active]` |

Anything else throws `InvalidArgumentException`: an array, a `DateTimeImmutable` (format it yourself),
`NAN`, `INF`.

Parameters that could bind the wrong value throw `InvalidArgumentException` before the query runs, and
Mago or PHPStan flag most of them before that:

- list and named keys mixed (`['a' => 1, 2]`): PDO would silently shift the values;
- a list that isn't keyed 0, 1, 2… (`[1 => 'a', 2 => 'b']`, or what `array_filter()` leaves): wrap it in
  `array_values()`;
- a name that can't be a placeholder (`'user-id'`), or one given twice (`'id'` and `':id'`);
- a value without a placeholder, or (MySQL, PostgreSQL) a placeholder without a value. The message names
  the statement and the parameters given; the driver's exception is the previous one.

```php
$db->fetchAll(
    <<<'SQL'
        SELECT
          *
        FROM
          users
        WHERE 1=1
          AND id = :id
        SQL,
    ['x' => 1],
);
// InvalidArgumentException: The parameters don't match the placeholders (given: :x) of: SELECT …
```

SQLite binds a placeholder left without a value as `NULL` instead of failing, so a test on SQLite won't
catch that one.

### A name used twice

PostgreSQL and SQLite accept the same name more than once in a statement, and bind the one value to every
place. MySQL and MariaDB, with native prepares, reject it (`SQLSTATE[HY093]: Invalid parameter number`).
So a query that repeats a name passes its tests on SQLite and fails in production on MySQL. Give each
place its own name, with the same value:

```php
$db->fetchAll(
    <<<'SQL'
        SELECT
          *
        FROM
          users
        WHERE 1=1
          AND (name = :name OR nickname = :nickname)
        SQL,
    ['name' => $name, 'nickname' => $name],
);
```

`Database` doesn't rename repeated names for you. To do it, it would have to find the placeholders in your
SQL, which means telling them apart from a `:word` inside a string literal, a comment or a quoted
identifier, from PostgreSQL's `::int` casts, and from what each server's dialect adds. PDO already does that
parsing when it prepares the statement; a second parser in this package that disagreed with it, even
rarely, would bind a value to the wrong place without an error, which is worse than the `HY093` you get
now. Turning on `PDO::ATTR_EMULATE_PREPARES` for MySQL makes repeated names work too, but for every query:
the values are then escaped into the SQL text by PHP instead of being sent apart from it.

If you write the SQL yourself and know it has none of those cases, a helper of your own is a few lines.
This one keeps the first `:name` and renames the next ones (`:name_2`, `:name_3`), copying the value:

```php
/**
 * For SQL you wrote, with no ':word' in a string literal or a comment. Keys without their colon.
 *
 * @param array<non-empty-string, int|float|string|bool|BackedEnum|null> $params
 *
 * @return array{string, array<non-empty-string, int|float|string|bool|BackedEnum|null>}
 */
function uniquePlaceholders(string $sql, array $params): array
{
    $seen = [];
    $sql = preg_replace_callback(
        '/(?<!:):([A-Za-z_]\w*)/', // not the second colon of a ::cast
        static function (array $m) use (&$seen, &$params): string {
            $count = $seen[$m[1]] = ($seen[$m[1]] ?? 0) + 1;
            if ($count === 1) {
                return $m[0];
            }

            $params["{$m[1]}_{$count}"] = $params[$m[1]];

            return ":{$m[1]}_{$count}";
        },
        $sql,
    );

    return [$sql, $params];
}

$users = $db->fetchAll(...uniquePlaceholders(
    <<<'SQL'
        SELECT
          *
        FROM
          users
        WHERE 1=1
          AND (name = :name OR nickname = :name)
        SQL,
    ['name' => $name],
));
```

The same idea fits a decorator around `DatabaseInterface`, like the [`TimedDatabase`](#timing-queries)
one, if you'd rather not call it at every query.

### Objects as parameters

`$params` takes an array, not an object, on purpose. The obvious shortcuts each bind the wrong thing:

- `jsonSerialize()` is the object's **API shape**: rename a JSON field (`email` → `emailAddress`) and the
  query breaks, or binds another column. It may also return nested arrays and objects.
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
        INSERT INTO
          users (name, email)
        VALUES
          (:name, :email)
        SQL,
    $user->toParams(),
);
```

### Reading rows

A `Row` is one fetched row, keyed by column name. Its getters return the column's type or throw
`LogicException`: a column that is missing or of another type is a schema mismatch, a bug, not an `Err`.

| Getter | Reads |
| --- | --- |
| `string($column)` | text |
| `int($column)` | an integer |
| `float($column)` | a float, or an int column as a float |
| `bool($column)` | a boolean (PostgreSQL) or `0` / `1` (MySQL, SQLite) |
| `enum($column, Status::class)` | the case of a backed enum whose value the column holds |
| `isNull($column)` | whether the column is `NULL`; ask before reading a nullable column |

`NUMERIC` and `DECIMAL` arrive as strings, to keep their precision: read them with `string()`.

```php
$row = $db->fetchOne(<<<'SQL'
    SELECT
      name
    FROM
      users
    WHERE 1=1
      AND id = 1
    SQL)->unwrap();

$row->int('name');  // LogicException: Column name holds string, not an int.
$row->string('nme'); // LogicException: The row has no column nme.
```

Two columns with the same name (`u.id` and `t.id` in a join) leave only the last, with no error. Alias them:
`u.id AS user_id, t.id AS team_id`.

Keep the conversion from a row to an entity in one static hydrator per entity:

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

`fetchAll()` returns a page of rows. `query()` returns a set you read one row at a time with `foreach`,
which closes the set even on `break`:

```php
$users = array_map(self::hydrate(...), $db->fetchAll(
    <<<'SQL'
        SELECT
          id,
          name,
          email,
          status,
          nickname
        FROM
          users
        WHERE 1=1
          AND status = :status
          AND id > :after
        ORDER BY
          id
        LIMIT
          50
        SQL,
    ['status' => Status::Active, 'after' => $afterId],
));

foreach ($db->query(<<<'SQL'
    SELECT
      id,
      email
    FROM
      users
    ORDER BY
      id
    LIMIT
      1000
    SQL) as $row) {
    $mailer->send($row->string('email'));
}
```

`query()` builds one `Row` at a time, but pdo_mysql and pdo_pgsql have already received the whole set when
the statement ran: see [Bounded results](#production-checklist).

An aggregate always returns one row, so `expect()` states that the `Err` can't happen:

```php
$total = $db
    ->fetchOne(
        <<<'SQL'
            SELECT
              COUNT(*) AS n
            FROM
              users
            WHERE 1=1
              AND status = ?
            SQL,
        [Status::Active],
    )
    ->expect('an aggregate always returns a row')
    ->int('n');
```

`COUNT(*)` is an integer on every driver. `SUM()` and `AVG()` of integers arrive as strings on MySQL and
PostgreSQL (exact decimals): read them with `string()`. So does `COALESCE(MAX(id), 0)` on MySQL when `id` is
`BIGINT UNSIGNED`: the signed `0` widens it to a decimal. Select `MAX(id)` alone and test `isNull()` instead. Alias
the column (`AS n`): unaliased, its name differs per driver.

### Timing queries

To log slow queries, wrap the `Database` in a decorator of your own. It hands itself to the work of
`transaction()` and `lock()`, so the statements inside them are timed too:

```php
use Closure;
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Contract\RowsInterface;
use Plumber\Result\Result;

final class TimedDatabase implements DatabaseInterface
{
    public bool $isConnected {
        get => $this->db->isConnected;
    }

    /** @param Closure(string $sql, float $milliseconds): void $onQuery */
    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Closure $onQuery,
    ) {}

    public function execute(string $sql, array $params = []): Result
    {
        return $this->timed($sql, fn(): Result => $this->db->execute($sql, $params));
    }

    public function query(string $sql, array $params = []): RowsInterface
    {
        return $this->timed($sql, fn(): RowsInterface => $this->db->query($sql, $params));
    }

    public function fetchOne(string $sql, array $params = []): Result
    {
        return $this->timed($sql, fn(): Result => $this->db->fetchOne($sql, $params));
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->timed($sql, fn(): array => $this->db->fetchAll($sql, $params));
    }

    public function transaction(callable $work): Result
    {
        return $this->db->transaction(fn(): Result => $work($this));
    }

    public function lock(string $name, callable $work, int $timeout = 0): Result
    {
        return $this->db->lock($name, fn(): Result => $work($this), $timeout);
    }

    public function lastInsertId(?string $sequence = null): string
    {
        return $this->db->lastInsertId($sequence);
    }

    public function connect(): void
    {
        $this->db->connect();
    }

    public function disconnect(): void
    {
        $this->db->disconnect();
    }

    /**
     * @template T
     * @param Closure(): T $run
     * @return T
     */
    private function timed(string $sql, Closure $run): mixed
    {
        $start = hrtime(true);
        try {
            return $run();
        } finally {
            ($this->onQuery)($sql, (hrtime(true) - $start) / 1e6);
        }
    }
}

$db = new TimedDatabase(new Database($driver), static function (string $sql, float $ms) use ($logger): void {
    if ($ms > 100) {
        $logger->warning('Slow query', ['sql' => $sql, 'ms' => round($ms)]);
    }
});
```

Bind the decorator as `DatabaseInterface`, once, like the `Database` itself. `query()` times running the
statement, not reading its rows. The callback runs for every statement: keep it cheap, and keep request
data out of what it captures, since it lives as long as the worker.

## Errors and defects

The line between the two decides what a caller writes. A **value** is something the caller can answer: it
comes back in a `Result`, and the caller narrows it with `isOk()` and `isErr()`. A **defect** is a bug or a
broken environment: it throws, and nothing local can fix it.

| What happened | You get |
| --- | --- |
| `fetchOne()` finds no row | `Err(RowNotFound)` |
| `execute()` breaks a unique, foreign-key, not-null or check constraint (SQLSTATE class 23) | `Err(ConstraintViolation)` |
| `lock()` can't take the lock in time | `Err(LockNotAcquired)` |
| `fromEnvironment()` finds an unset or unusable variable | `Err(MissingSetting)` or `Err(InvalidSetting)` |
| the SQL is wrong, a table is missing, the server is unreachable | `PDOException` |
| a parameter can't be bound as given | `InvalidArgumentException`, before anything is sent |
| a getter asks a column for the wrong type, or for a column the row lacks | `LogicException` |
| `transaction()` is nested, or the work of `transaction()` or `lock()` calls `disconnect()` | `LogicException` |

A constraint violation is a value only through `execute()`. The same violation raised by `query()`,
`fetchOne()` or `fetchAll()` (an `INSERT … RETURNING` read through them) throws.

The error classes carry what you need to decide, and two of them carry what must not reach a client:

- `ConstraintViolation::$sqlState` is the SQLSTATE (`23000`, `23505` on PostgreSQL), the same on every
  driver, unlike the drivers' own error codes.
- `ConstraintViolation::$driverCode` is the driver's own code, for MySQL and MariaDB, which report every
  violation as `23000`: `1062` a duplicate key, `1452` a missing parent row, `1451` a row still
  referenced, `1048` a `NULL` in a `NOT NULL` column. PostgreSQL's SQLSTATE already tells them apart
  (`23505`, `23503`, `23502`); SQLite reports `19` for all of them.
- `ConstraintViolation::$message` is the driver's, and quotes the offending value and key: "Duplicate entry
  'a@b.c' for key 'users.email'".
- `RowNotFound::$sql` and `$params` are the query, and the parameters may be secrets.

`json_encode()` leaves the message and the parameters out (`{"sqlState":"23000","driverCode":1062}`,
`{"sql":"SELECT …"}`), so an `Err` encoded by mistake doesn't leak them; a log of the object itself still
shows them. Log them; map them to an error of your own before answering ([Security](/reference/security#database)). The
repository below does exactly that.

### A repository

The repository is where database errors become the domain's own: callers see `UserNotFound` and
`EmailTaken`, never `RowNotFound` or a SQLSTATE.

```php
use Plumber\Result\Result;
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Error\ConstraintViolation;
use Plumber\Database\Error\RowNotFound;
use Plumber\Database\ValueObject\Row;

use function Plumber\Result\err;
use function Plumber\Result\ok;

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
                    SELECT
                      id,
                      name,
                      email,
                      status,
                      nickname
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

    /** @return Result<int, EmailTaken> the new user's id */
    public function add(NewUser $user): Result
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
            ->map(fn(): int => (int) $this->db->lastInsertId())
            ->mapErr(static fn(ConstraintViolation $_): EmailTaken => new EmailTaken($user->email));
    }

    /** @return Result<null, UserNotFound> */
    public function rename(int $id, string $name): Result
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
}
```

Each method has a different error path. `find()` turns a missing row into `UserNotFound`. `add()` turns the
unique key on `email` into `EmailTaken`. `rename()` has no constraint to break (`expect()` states that), so
the only failure is an id that matched no row, read from the affected-rows count.

`lastInsertId()` is portable: MySQL's `LAST_INSERT_ID()`, PostgreSQL's `LASTVAL()`, SQLite's rowid. Read it
right after an `INSERT` that affected a row.

- An `INSERT` that inserted nothing (`INSERT IGNORE`, `ON CONFLICT DO NOTHING`) leaves an id it didn't
  insert: an earlier one, `0`, or a skipped sequence value. Check the affected rows first
  (`->ensure(static fn(int $rows): bool => $rows === 1, …)`).
- `INSERT … RETURNING id` read with `fetchOne()` works too (PostgreSQL, SQLite 3.35+, MariaDB 10.5+; not
  MySQL), but a constraint violation then throws: only `execute()` turns
  it into a value.

`ConstraintViolation::from()` turns the exception into the `Err`, and returns `null` for any other one:

```php
/** @return Result<int, ConstraintViolation> the new user's id */
function insertUser(DatabaseInterface $db, string $email): Result
{
    try {
        return ok($db
            ->fetchOne(
                <<<'SQL'
                    INSERT INTO
                      users (email)
                    VALUES
                      (?)
                    RETURNING
                      id
                    SQL,
                [$email],
            )
            ->expect('RETURNING returns the inserted row')
            ->int('id'));
    } catch (PDOException $e) {
        return err(ConstraintViolation::from($e) ?? throw $e);
    }
}
```

Inside `transaction()` on PostgreSQL, return that `Err`: the violation aborted the transaction.

### Using Result

A handful of `Result` methods cover data access; reach for the rest only when the code reads better for it.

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

`transaction()` runs the work between `BEGIN` and `COMMIT`. **Only an `Ok` commits.** An `Err` rolls back
and is returned. An exception rolls back and propagates.

Two statements chain with `andThen()`: the second runs only if the first returned `Ok`. This transfer has a
`CHECK (balance >= 0)` on the column, so an overdraft is a constraint violation, which becomes the domain's
error:

```php
$result = $db->transaction(static fn(DatabaseInterface $db): Result => $db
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

With account 1 at 100 and account 2 at 0, a transfer of 30 commits (70 and 30). A transfer of 500 returns
`Err(InsufficientFunds)` and both balances stay as they were.

From three steps on, or when a later step needs an earlier value, result-php's `gen()` reads top to
bottom: `yield from $result->bind()` gives the `Ok` value, or ends the work with the `Err`, which rolls
back. Here the second insert fails on a foreign key, and the first insert is undone with it:

```php
use function Plumber\Result\gen;

$result = $db->transaction(static fn(DatabaseInterface $db): Result => gen(
    static function () use ($db, $user, $teamId): Generator {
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
            ->map(static fn(): int => (int) $db->lastInsertId())
            ->mapErr(static fn(ConstraintViolation $_): EmailTaken => new EmailTaken($user->email))
            ->bind();

        // a team id that doesn't exist breaks the foreign key: a ConstraintViolation too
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
            ->mapErr(static fn(ConstraintViolation $_): TeamNotFound => new TeamNotFound($teamId))
            ->bind();

        return ok($id);
    },
));

// $result is Err(TeamNotFound), and `users` has no new row.
```

The rules around the work:

- It must return a `Result`. A closure that forgets its `return` throws a `TypeError`, after the rollback.
- Transactions don't nest: a second `transaction()` inside the work throws `LogicException`, and so does
  `disconnect()`.
- If the connection dies mid-transaction, the rollback failure doesn't hide the exception your work threw.
- A deadlock or a serialization failure throws, and is never retried for you:
  [retry it yourself](#deadlocks-serialization-failures-and-a-busy-sqlite-file) when the work only touches
  the database.
- A failing `COMMIT` (a deferred constraint, a dead connection) is not an `Err`. It throws the
  `PDOException`, after the transaction is rolled back, or the connection dropped when it can't be.

### PostgreSQL aborts a failed transaction

On PostgreSQL a failed statement, a constraint violation too, aborts the transaction: nothing more runs in
it, and its `COMMIT` rolls everything back without an error. MariaDB, MySQL and SQLite only undo the failed
statement.

So return the `Err` (or `mapErr()` it into your own) to roll back, and don't recover from it with `catch()`
or `ok()` to carry on. If the work does, `transaction()` throws the `PDOException` (SQLSTATE `25P02`,
"current transaction is aborted") instead of returning an `Ok` for data that was not stored.

To carry on after a statement that may fail, avoid the failure (`INSERT … ON CONFLICT DO NOTHING`), or
wrap the statement in a savepoint and roll back to it when it fails, which undoes only that statement:

```php
$result = $db->transaction(static function (DatabaseInterface $db) use ($userId): Result {
    (void) $db->execute('SAVEPOINT badge');
    $badge = $db->execute(
        <<<'SQL'
            INSERT INTO
              badges (user_id, name)
            VALUES
              (?, ?)
            SQL,
        [$userId, 'early'],
    );
    // a badge the user already has is fine: undo that insert only, and carry on
    (void) $db->execute($badge->isOk() ? 'RELEASE SAVEPOINT badge' : 'ROLLBACK TO SAVEPOINT badge');

    return $db->execute(
        <<<'SQL'
            UPDATE
              users
            SET
              onboarded = 1
            WHERE 1=1
              AND id = ?
            SQL,
        [$userId],
    );
});
```

It works the same on MySQL, MariaDB and SQLite, where it is rarely needed: they only undo the failed
statement anyway. There is no helper for it: a savepoint is two statements you can see.

<ArchifyDiagram name="database-transaction" title="Life of Database::transaction()" :height="740" />

### Deadlocks, serialization failures and a busy SQLite file

Two transactions that wait for each other end with the server rolling one back, and `transaction()` throws
its `PDOException` after the rollback. Nothing retries it: the work may have done something outside the
database (sent an email, dispatched an event) that must not happen twice. When it hasn't, run it again:

| Driver | Exception | Means |
|---|---|---|
| MySQL, MariaDB | SQLSTATE `40001`, code `1213` | deadlock: the transaction was rolled back |
| PostgreSQL | SQLSTATE `40P01` | deadlock |
| PostgreSQL | SQLSTATE `40001` | serialization failure (`REPEATABLE READ`, `SERIALIZABLE`), at a statement or at `COMMIT` |
| SQLite | SQLSTATE `HY000`, `errorInfo[1]` `5` or `6` | `SQLITE_BUSY` or `SQLITE_LOCKED`: another connection is writing |

MySQL's lock wait timeout (code `1205`) only undoes the statement that waited, unless the server runs with
`innodb_rollback_on_timeout`: retrying the whole transaction is your call.

```php
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Result\Result;

/**
 * $work runs again after a deadlock or a serialization failure, so it must only touch the database.
 */
function transactionWithRetry(DatabaseInterface $db, callable $work, int $attempts = 3): Result
{
    for ($attempt = 1; ; ++$attempt) {
        try {
            return $db->transaction($work);
        } catch (PDOException $e) {
            $retry = in_array($e->getCode(), ['40001', '40P01'], true)
                || in_array($e->errorInfo[1] ?? null, [5, 6], true) && $e->getCode() === 'HY000';
            if (!$retry || $attempt >= $attempts) {
                throw $e;
            }

            usleep(random_int(10_000, 50_000) * $attempt); // back off, so both don't collide again
        }
    }
}
```

On SQLite, `PDO::ATTR_TIMEOUT` is how long a statement waits for another connection's write to end, but a
transaction that **reads, then writes** while another connection writes fails at once with `SQLITE_BUSY`,
whatever the timeout: waiting could deadlock the two. Begin the work with its write (the `UPDATE` before the
`SELECT`), or retry it as above.

### Isolation levels

`transaction()` runs at the server's default level: `REPEATABLE READ` on MySQL and MariaDB, `READ
COMMITTED` on PostgreSQL. For one transaction that needs another, set it where each server expects it:

```php
// MySQL, MariaDB: right before transaction(), for the next transaction only
(void) $db->execute('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
$result = $db->transaction($work);

// PostgreSQL: the first statement of the work, before any query
$result = $db->transaction(static function (DatabaseInterface $db) use ($work): Result {
    (void) $db->execute('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');

    return $work($db);
});
```

- On MySQL nothing may run between the two: each statement in autocommit is a transaction of its own, and
  would use the level up. Inside a transaction the `SET` fails (error `1568`). Never use `SET SESSION`: the
  connection, and so the level, outlives the request in a worker.
- SQLite has no levels: its transactions are serializable.
- A stricter level fails more often with a serialization failure (`40001`):
  [retry it](#deadlocks-serialization-failures-and-a-busy-sqlite-file).

### A job queue

Several workers can each claim a different pending job with `FOR UPDATE SKIP LOCKED` (MySQL 8.0+,
MariaDB 10.6+, PostgreSQL 9.5+). The claim and the update must run in one `transaction()`: outside one, each
statement commits at once and `FOR UPDATE` locks nothing.

```php
$job = $db->transaction(static fn(DatabaseInterface $db): Result => $db
    ->fetchOne(<<<'SQL'
        SELECT
          id,
          payload
        FROM
          jobs
        WHERE 1=1
          AND status = 'pending'
        ORDER BY
          id
        LIMIT
          1
        FOR UPDATE SKIP LOCKED
        SQL)
    ->andThen(static fn(Row $job): Result => $db
        ->execute(
            <<<'SQL'
                UPDATE
                  jobs
                SET
                  status = 'running'
                WHERE 1=1
                  AND id = ?
                SQL,
            [$job->int('id')],
        )
        ->map(static fn(): Row => $job)));
// Err(RowNotFound): no pending job
```

SQLite has no `FOR UPDATE`, and needs none: one connection writes at a time. Claim with one statement:

```php
$job = $db->fetchOne(<<<'SQL'
    UPDATE
      jobs
    SET
      status = 'running'
    WHERE 1=1
      AND id = (
        SELECT
          id
        FROM
          jobs
        WHERE 1=1
          AND status = 'pending'
        ORDER BY
          id
        LIMIT
          1
      )
    RETURNING
      id,
      payload
    SQL);
```

A worker that dies leaves its job `running`: store when it started, and put old ones back to `pending`.

## Locks

`lock()` runs work holding a named advisory lock: a mutex across processes and servers (MySQL `GET_LOCK`,
PostgreSQL `pg_try_advisory_lock`, SQLite `flock`). Use it for a scheduled job that must not run twice at
once.

```php
$result = $db->lock('nightly-report', static fn(DatabaseInterface $db): Result => $db->transaction(
    static fn(DatabaseInterface $db): Result => $db->execute(
        <<<'SQL'
            DELETE FROM
              sessions
            WHERE 1=1
              AND expires < ?
            SQL,
        [$now],
    ),
), timeout: 5);

if ($result->isErr() && $result->unwrapErr() instanceof LockNotAcquired) {
    return; // another process held the lock for the whole timeout: skip this run
}
```

`lock()` waits up to `timeout` seconds (`0`, the default, tries once), then returns `Err(LockNotAcquired)`
without running the work. An `Err` of the work itself comes back as it is, so tell them apart by type.

- The lock is released when the work returns or throws, and when the connection dies.
- Taking a lock this connection already holds (the same name) throws `LogicException`.
- Put a transaction inside the lock, as above, so the lock is held until after the commit.
- `$timeout` is the only wait. `innodb_lock_wait_timeout` and `lock_timeout` govern the row and table locks
  the work takes, not this one.
- SQLite has no named locks: `flock()` on a file in the temp directory, keyed by the database path and the
  name. Every in-memory database shares one key space.

## Example: reserving an order's stock

Reserving stock is where a shop loses money when concurrency goes wrong: two customers both get the last
unit, a double click reserves twice, a payment lands on a hold that has just been released. This example
handles all of it with plain SQL, and shows how little the package has to add to make that safe.

The database does the hard part: row locks, conditional updates that check and write in one step, and
rollback. `Database` is the thin layer that makes every outcome explicit:

- a business failure (out of stock, wrong status) is an `Err` you have to handle, and `#[\NoDiscard]`
  warns when a `Result` is ignored;
- an infrastructure failure (a lost connection, a failed `COMMIT`) throws, and never looks like a business
  answer;
- `transaction()` commits only an `Ok`, and rolls back on an `Err` or an exception;
- `lock()` is released on every path, and a dead connection is never replaced while the work still needs it,
  which is what keeps a long-lived worker safe.

<ArchifyDiagram name="database-order-status" title="An order's status: every step checks the one before" :height="420" />

### The schema

The order's `status` is a small state machine: `pending` → `reserved` → `paid`, or `reserved` →
`released` when the customer cancels or the hold runs out. Each step only starts from the status before it.

```sql
CREATE TABLE orders (
    id INTEGER PRIMARY KEY,
    status VARCHAR(10) NOT NULL DEFAULT 'pending'
        CHECK (status IN ('pending', 'reserved', 'paid', 'released')),
    reserved_until TIMESTAMP NULL
);
CREATE INDEX orders_expiry ON orders (status, reserved_until);
CREATE TABLE products (
    id INTEGER PRIMARY KEY,
    stock INTEGER NOT NULL CHECK (stock >= 0)
);
CREATE TABLE order_lines (
    order_id INTEGER NOT NULL,
    product_id INTEGER NOT NULL,
    quantity INTEGER NOT NULL CHECK (quantity > 0),
    PRIMARY KEY (order_id, product_id),
    FOREIGN KEY (order_id) REFERENCES orders (id),
    FOREIGN KEY (product_id) REFERENCES products (id)
);
```

The same SQL works on SQLite, PostgreSQL and MySQL 8.0.16+ (older MySQL parses a `CHECK` and ignores it).
The foreign keys are table constraints, not `REFERENCES` after a column: MySQL parses that form and ignores
it. Generating the ids is left out, since each server does it differently.
The `CHECK` on `stock` is the last line of defence: the code below never lets the stock go negative, but a
statement written elsewhere without the right `WHERE` gets a `ConstraintViolation` instead of overselling.

### The code

One class with four operations, a status enum, and one class per failure, so that a caller can tell them
apart by type. `transactionWithRetry()` is the one from
[Deadlocks, serialization failures and a busy SQLite file](#deadlocks-serialization-failures-and-a-busy-sqlite-file).

```php
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Error\LockNotAcquired;
use Plumber\Database\Error\RowNotFound;
use Plumber\Database\ValueObject\Row;
use Plumber\Result\Result;

use function Plumber\Result\err;
use function Plumber\Result\ok;

enum OrderStatus: string
{
    case Pending = 'pending';
    case Reserved = 'reserved';
    case Paid = 'paid';
    case Released = 'released';
}

/** Another request is changing this order right now: try again in a moment. */
final readonly class OrderBusy
{
    public function __construct(public int $orderId) {}
}

final readonly class OrderNotFound
{
    public function __construct(public int $orderId) {}
}

/** The order isn't in the status this step starts from; $status is the one it is in. */
final readonly class WrongStatus
{
    public function __construct(public int $orderId, public OrderStatus $status) {}
}

/** A line asks for more than is in stock; $available is what the transaction saw. */
final readonly class OutOfStock
{
    public function __construct(public int $productId, public int $requested, public int $available) {}
}

final readonly class OrderStock
{
    public function __construct(
        private DatabaseInterface $db,
        private int $lockTimeout = 2,
    ) {}

    /**
     * Takes the stock of every line, or of none, and holds it until $until.
     *
     * @return Result<null, OrderBusy|OrderNotFound|WrongStatus|OutOfStock>
     */
    public function reserve(int $orderId, DateTimeImmutable $until): Result
    {
        return $this->exclusively($orderId, fn(DatabaseInterface $db): Result => $this
            ->transition($db, $orderId, OrderStatus::Pending, OrderStatus::Reserved, $until)
            ->andThen(fn(): Result => $this->takeStock($db, $orderId)));
    }

    /**
     * The payment arrived: the reserved stock is sold.
     *
     * @return Result<null, OrderBusy|OrderNotFound|WrongStatus>
     */
    public function confirm(int $orderId): Result
    {
        return $this->exclusively($orderId, fn(DatabaseInterface $db): Result => $this
            ->transition($db, $orderId, OrderStatus::Reserved, OrderStatus::Paid));
    }

    /**
     * Cancelled, or the hold ran out: the stock goes back.
     *
     * @return Result<null, OrderBusy|OrderNotFound|WrongStatus>
     */
    public function release(int $orderId): Result
    {
        return $this->exclusively($orderId, fn(DatabaseInterface $db): Result => $this
            ->transition($db, $orderId, OrderStatus::Reserved, OrderStatus::Released)
            ->andThen(fn(): Result => $this->returnStock($db, $orderId)));
    }

    /**
     * For a scheduled job: releases up to 100 holds that ran out before $now. Safe to run in several workers
     * at once, since each order can only be released once.
     *
     * @return int the orders released
     */
    public function releaseExpired(DateTimeImmutable $now): int
    {
        $expired = $this->db->fetchAll(
            <<<'SQL'
                SELECT
                  id
                FROM
                  orders
                WHERE 1=1
                  AND status = :status
                  AND reserved_until < :now
                ORDER BY
                  reserved_until
                LIMIT
                  100
                SQL,
            ['status' => OrderStatus::Reserved, 'now' => self::utc($now)],
        );

        // OrderBusy (a payment is being confirmed) or WrongStatus (it just was): skip it.
        return count(array_filter(
            $expired,
            fn(Row $order): bool => $this->release($order->int('id'))->isOk(),
        ));
    }

    /**
     * One request at a time per order, in a transaction that runs again after a deadlock.
     *
     * @template E
     *
     * @param Closure(DatabaseInterface): Result<null, E> $work
     *
     * @return Result<null, E|OrderBusy>
     */
    private function exclusively(int $orderId, Closure $work): Result
    {
        return $this->db
            ->lock(
                "order-{$orderId}",
                static fn(DatabaseInterface $db): Result => transactionWithRetry($db, $work),
                timeout: $this->lockTimeout,
            )
            ->mapErr(static fn(object $e): object => $e instanceof LockNotAcquired ? new OrderBusy($orderId) : $e);
    }

    /**
     * Moves the order to $to if it is still in $from. The check and the write are one statement, so no other
     * request can come in between them.
     *
     * @return Result<null, OrderNotFound|WrongStatus>
     */
    private function transition(
        DatabaseInterface $db,
        int $orderId,
        OrderStatus $from,
        OrderStatus $to,
        ?DateTimeImmutable $until = null,
    ): Result {
        $moved = $db
            ->execute(
                <<<'SQL'
                    UPDATE
                      orders
                    SET
                      status = :to,
                      reserved_until = :until
                    WHERE 1=1
                      AND id = :id
                      AND status = :from
                    SQL,
                ['to' => $to, 'until' => $until === null ? null : self::utc($until), 'id' => $orderId, 'from' => $from],
            )
            ->expect('the CHECK allows every status of the enum');
        if ($moved === 1) {
            return ok(null);
        }

        // Nothing moved: a missing order, or one in another status.
        return $db
            ->fetchOne(
                <<<'SQL'
                    SELECT
                      status
                    FROM
                      orders
                    WHERE 1=1
                      AND id = ?
                    SQL,
                [$orderId],
            )
            ->mapErr(static fn(RowNotFound $_): OrderNotFound => new OrderNotFound($orderId))
            ->andThen(static fn(Row $order): Result => err(
                new WrongStatus($orderId, $order->enum('status', OrderStatus::class)),
            ));
    }

    /** @return Result<null, OutOfStock> */
    private function takeStock(DatabaseInterface $db, int $orderId): Result
    {
        foreach ($this->lines($db, $orderId) as $line) {
            $product = $line->int('product_id');
            $quantity = $line->int('quantity');
            $taken = $db
                ->execute(
                    <<<'SQL'
                        UPDATE
                          products
                        SET
                          stock = stock - :quantity
                        WHERE 1=1
                          AND id = :product
                          AND stock >= :needed
                        SQL,
                    ['quantity' => $quantity, 'needed' => $quantity, 'product' => $product],
                )
                ->expect('the WHERE keeps the stock from going below zero');
            if ($taken === 0) {
                $available = $db
                    ->fetchOne(
                        <<<'SQL'
                            SELECT
                              stock
                            FROM
                              products
                            WHERE 1=1
                              AND id = ?
                            SQL,
                        [$product],
                    )
                    ->map(static fn(Row $row): int => $row->int('stock'))
                    ->unwrapOr(0);

                // The Err rolls back the claim and every line taken before this one.
                return err(new OutOfStock($product, $quantity, $available));
            }
        }

        return ok(null);
    }

    /** @return Result<null, never> */
    private function returnStock(DatabaseInterface $db, int $orderId): Result
    {
        foreach ($this->lines($db, $orderId) as $line) {
            (void) $db
                ->execute(
                    <<<'SQL'
                        UPDATE
                          products
                        SET
                          stock = stock + :quantity
                        WHERE 1=1
                          AND id = :product
                        SQL,
                    ['quantity' => $line->int('quantity'), 'product' => $line->int('product_id')],
                )
                ->expect('adding stock back breaks no constraint');
        }

        return ok(null);
    }

    /**
     * In product order: two orders that share products lock those rows in the same order, so they can't
     * deadlock each other.
     *
     * @return list<Row>
     */
    private function lines(DatabaseInterface $db, int $orderId): array
    {
        return $db->fetchAll(
            <<<'SQL'
                SELECT
                  product_id,
                  quantity
                FROM
                  order_lines
                WHERE 1=1
                  AND order_id = ?
                ORDER BY
                  product_id
                SQL,
            [$orderId],
        );
    }

    private static function utc(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
```

### Every step is a compare-and-set

`transition()` is the heart of it. `UPDATE orders SET status = :to … WHERE id = :id AND status = :from`
reads the status and writes the new one in a single statement, and the database locks the row while it
does. Whatever runs at the same time, exactly one request moves an order out of a status; every other one
changes 0 rows. 0 rows is then read once more, only to tell the caller why: no such order, or the status it
is in now.

That one rule gives the rest for free:

- **A step sent twice has no second effect.** A double click, or a client that resends after a lost answer,
  gets `WrongStatus` with the status the first request left: `reserved` means it already happened.
- **Racing steps can't both win.** A payment and the expiry job both start from `reserved`: whichever
  commits first decides, and the other gets `WrongStatus(paid)` or `WrongStatus(released)`.
- **No `SELECT … FOR UPDATE`.** The `UPDATE` takes the row lock itself, so there is no read-then-write gap
  to protect.

### Two customers, one last unit

Product 20 has one unit left, and two workers reserve orders 1 and 2 that both want it, at the same moment:

1. Each takes its own order's lock (`order-1`, `order-2`): different names, so neither waits.
2. Each claims its own order: different rows, no conflict.
3. Worker 1 runs `UPDATE products SET stock = stock - 1 WHERE id = 20 AND stock >= 1` first. The stock is 1,
   so it takes the unit, and keeps the row locked until its `COMMIT`.
4. Worker 2 runs the same statement and waits for that row lock.
5. Worker 1 commits; the stock is 0. Worker 2's statement resumes and checks its `WHERE` against the row as
   it is now: `0 >= 1` is false, 0 rows. InnoDB does this at its default `REPEATABLE READ` (an `UPDATE`
   always reads the latest committed row), PostgreSQL at its default `READ COMMITTED`.
6. Worker 2 returns `Err(OutOfStock(20, 1, 0))`. Its transaction rolls back, claim included, so order 2 is
   `pending` again and the customer can change it and try once more.

On SQLite only one connection writes at a time: worker 2's first write waits until worker 1 commits
(`PDO::ATTR_TIMEOUT`), then runs against the committed data, with the same result. If the wait runs out,
`SQLITE_BUSY` is retried by `transactionWithRetry()`. At `REPEATABLE READ` or `SERIALIZABLE` on PostgreSQL,
step 5 is a serialization failure (`40001`) instead: the retry runs worker 2's work again, which then finds
the stock at 0. The answer is the same, one round trip later.

### Why it is built this way

- **The lock is outside the transaction**, so it is held until after the `COMMIT`. It isn't what keeps the
  data right (the compare-and-set does that); it serializes the steps of one order, so a second request
  gets `OrderBusy` at once instead of waiting on row locks and failing later.
- **The stock is taken by a conditional `UPDATE`** (`stock >= :needed`): 0 rows means not enough, with no
  row to read first. The quantity is bound twice under two names, since MySQL refuses
  [a name used twice](#a-name-used-twice).
- **Lines are taken and returned in product order.** Two orders that share products then lock those rows in
  the same order, and can't deadlock each other. Other code can still deadlock with this: that is what
  the retry is for.
- **Every transaction starts with a write** (the claim). On SQLite a transaction that reads first
  [can't wait for the write lock](#deadlocks-serialization-failures-and-a-busy-sqlite-file).
- **`OutOfStock` is returned, not thrown.** The `Err` rolls back the claim and every line taken before the
  short one. 0 rows is not a failed statement, so a PostgreSQL transaction isn't aborted either.
- **`$available` comes from the same transaction**, after the failed `UPDATE`: good enough for "only 2
  left", but it may have changed by the time the customer reads it.
- **The caller passes the time** (`$until`, `$now`), and the database stores it in UTC: no hidden clock, and
  the expiry job is testable.
- **No side effects inside the work.** `transactionWithRetry()` can run it more than once. Send the email or
  dispatch the event after the method returns `Ok`, when the change is committed.

### Using it

A controller maps each failure to a status code. The `PDOException` cases are not in the `Result`: they
throw, and your error handling answers them (a 500, or a 503 if you map `PDOException` to it).

```php
// POST /orders/{id}/reserve
$status = $stock->reserve($orderId, new DateTimeImmutable('+15 minutes'))->match(
    ok: static fn(): int => 200,
    err: static fn(object $e): int => match (true) {
        // The same request again, after its answer got lost: it already happened.
        $e instanceof WrongStatus && $e->status === OrderStatus::Reserved => 200,
        $e instanceof OrderNotFound => 404,
        $e instanceof OrderBusy, $e instanceof WrongStatus, $e instanceof OutOfStock => 409,
    },
);
```

The payment provider's webhook calls `confirm()`: `WrongStatus(paid)` is a resent webhook (answer 200),
`WrongStatus(released)` a payment that came after the hold was released (refund it, or reserve again). A
hold that ran out but hasn't been released yet can still be confirmed: its stock is still held.

A scheduled job calls `$stock->releaseExpired(new DateTimeImmutable())` every minute. It needs no lock of
its own: two runs at once release each order once, and skip the ones a request is busy with.

### Every way out

| What happens | Where | What comes back | What was written | What to answer |
|---|---|---|---|---|
| Another request is changing the order for 2 s | `lock()` | `Err(OrderBusy)` | nothing: the work never ran | 409, retry in a moment |
| The order doesn't exist | `transition()` | `Err(OrderNotFound)` | nothing | 404 |
| `reserve()` again (a double click, a resend after a lost answer) | `transition()` | `Err(WrongStatus(reserved))` | nothing new | 200: it is the same reservation |
| `reserve()` on a paid or released order | `transition()` | `Err(WrongStatus)` | nothing | 409 |
| A line asks for more than is left | `takeStock()` | `Err(OutOfStock)` with requested and available | nothing: the claim and earlier lines are rolled back | 409, "only N left" |
| `confirm()` again (a resent webhook) | `transition()` | `Err(WrongStatus(paid))` | nothing new | 200 |
| `confirm()` after the hold was released | `transition()` | `Err(WrongStatus(released))` | nothing | refund, or reserve again |
| A deadlock, a serialization failure, `SQLITE_BUSY` | any statement, or the `COMMIT` | rolled back and run again, up to 3 times; then the `PDOException` | nothing until an attempt commits | 503, the client retries |
| The connection is lost | any statement | the `PDOException`, never retried: the dead connection is kept until the lock ends, then dropped | nothing: the server rolls back | 503; the next request reconnects, and the compare-and-set makes the resend safe |
| The `COMMIT` fails | `transaction()` | the `PDOException` | rolled back, or the connection dropped | 503, as above |
| A bug throws in the work | anywhere | the exception, after the rollback; the lock is released | nothing | 500, and a log entry |
| Releasing the lock fails | `lock()` | the work's own result | what the transaction committed | nothing: the connection is dropped, which releases the lock |

<ArchifyDiagram name="database-reservation" title="reserve(): the happy path, and every way out" :height="720" />

### Who does what

| Concern | Handled by |
|---|---|
| Two buyers, one unit | the database: the row lock of a conditional `UPDATE` |
| All lines or none | the database's transaction; `transaction()` commits only an `Ok` |
| A step sent twice, or two steps racing | the compare-and-set on `status` |
| Out of stock, wrong status | your `Err` types; `#[\NoDiscard]` warns when a `Result` is dropped |
| A lost connection, a failed `COMMIT` | a `PDOException`, never an `Err`; rolled back, the dead connection dropped |
| One request per order | `lock()`, released on every path, and with the connection |
| Deadlocks | product order for the ones you can avoid, `transactionWithRetry()` for the rest |
| A worker that lives for thousands of requests | `Database`: one connection, never replaced in the middle of a lock or a transaction |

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
  LIMIT 50`, as in [Reading rows](#reading-rows)), and give `fetchOne()` a `LIMIT 1` when the `WHERE` isn't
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
  waits for another one, except in a transaction that read first: [retry it](#deadlocks-serialization-failures-and-a-busy-sqlite-file).

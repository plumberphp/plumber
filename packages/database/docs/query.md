---
description: "Run queries, read rows, bind parameters, map results and time queries."
---

# Querying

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
the statement ran: see [Bounded results](/database/production#production-checklist).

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
use Plumber\{Database\Contract\DatabaseInterface, Database\Contract\RowsInterface, Result\Result};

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

    public function reset(): void
    {
        $this->db->reset();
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

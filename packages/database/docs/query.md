---
description: "Run queries and bind parameters, read Rows and map them to your own types, and tell an expected failure (an Err) from a defect (a throw)."
---

# Queries

| Method | Returns |
| --- | --- |
| `fetchOne($sql, $params)` | `Result<Row, RowNotFound>`: one row that may be missing |
| `fetchAll($sql, $params)` | `list<Row>`, empty when nothing matches |
| `query($sql, $params)` | `RowsInterface`: rows one at a time, with `foreach` |
| `execute($sql, $params)` | `Result<int, ConstraintViolation>`: the rows an `INSERT`, `UPDATE` or `DELETE` affected |
| `lastInsertId()` | `int`: the id the last `INSERT` generated |

All five are `#[\NoDiscard]`: for a statement that can't violate a constraint, write `(void) $db->execute(…)`, or
`->expect('why')` to throw on the impossible `Err`. On every driver, an `UPDATE` counts the rows it matched, changed
or not.

## Writing SQL

Write SQL as a nowdoc, `<<<'SQL'`, so nothing is interpolated, and pass values in `$params`: a list for `?`
placeholders, or keyed by name for `:name` ones. Each binds with its type (`int`, `float`, `string`, `bool`, `null`, a
backed enum's value). Anything else, and parameters that could bind the wrong value (list and named keys mixed, a name
given twice, a value without a placeholder), throw `InvalidArgumentException` before the query runs.

**One statement per call**: SQLite silently runs only the first of two; MySQL and PostgreSQL refuse them. A
schema goes through `script()` ([Schema and migrations](/cookbook/schema-and-migrations)), never with request data.

### A name used twice

PostgreSQL and SQLite bind one value to every place a `:name` appears. MySQL throws `InvalidArgumentException`, so
the query passes on SQLite and fails in production: give each place its own name. SQLite also binds a placeholder left
without a value as `NULL`.

### Sort keys and search terms

A placeholder binds a value, never a column name or a keyword. A sort order the client picks, direction
included, goes through a `match` of your own, and the SQL interpolates only the string it returns, never the key:

```php
$orderBy = match ($sort) {
    'name' => 'name, id',
    'newest' => 'created_at DESC, id DESC',
    default => 'id', // an unknown key: your default order, or answer 400
};
$rows = $db->fetchAll(<<<SQL
    SELECT
      *
    FROM
      products
    ORDER BY
      {$orderBy}
    LIMIT
      50
    SQL);
```

A bound `LIKE` pattern can't inject SQL, but `%` and `_` in it are still wildcards: a search for `50%` finds `500`, and
`%` alone finds every row. Escape both, and the escape character itself, then name it with `ESCAPE`. Use `!`, not
`\`: MySQL reads `'\'` as a string that never ends.

```php
$pattern = '%' . strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';

$rows = $db->fetchAll(<<<'SQL'
    SELECT
      *
    FROM
      products
    WHERE 1=1
      AND name LIKE :pattern ESCAPE '!'
    LIMIT
      50
    SQL, ['pattern' => $pattern]);
```

## Reading rows

A `Row` is one row, keyed by column name, read with typed getters: `string()`, `int()`, `float()`, `bool()`,
`enum($column, Status::class)`, and `isNull()` first for a nullable column. A missing column or another type throws
`LogicException`: a schema mismatch is a defect. `NUMERIC` and `DECIMAL` arrive as strings, and so does `SUM()` on
MySQL and PostgreSQL: read them with `string()`. Alias computed and shared columns (`COUNT(*) AS n`,
`u.id AS user_id`): the last of two equal names wins.

A handler can't return a `Row`: encoding one throws, as it would send every column, a password hash too. Map rows to
your own types, in one hydrator per entity:

```php
private static function hydrate(Row $row): User
{
    return new User(
        $row->int('id'),
        $row->string('email'),
        $row->enum('status', Status::class),
        $row->isNull('nickname') ? null : $row->string('nickname'),
    );
}

$users = array_map(self::hydrate(...), $db->fetchAll($sql, ['after' => $afterId]));
```

`query()` builds one `Row` at a time and closes the set even on `break`, but pdo_mysql and pdo_pgsql receive the whole
result when the statement runs: `LIMIT` every list. Read `lastInsertId()` right after an `INSERT` that affected a row:
with none to read, it throws `LogicException`.

## Errors and defects

An **expected failure** is an `Err` the caller answers; a **defect** (a bug, a broken environment) throws.

| What happened | You get |
| --- | --- |
| `fetchOne()` finds no row | `Err(RowNotFound)` |
| `execute()` breaks a unique, foreign-key, not-null or check constraint | `Err(ConstraintViolation)` |
| `lock()` can't take the lock in time | `Err(LockNotAcquired)` |
| wrong SQL, a missing table, an unreachable server | `PDOException` |
| a parameter that can't be bound as given | `InvalidArgumentException`, before the statement runs |
| a getter asked for a missing column or another type | `LogicException` |
| a nested `transaction()`; `disconnect()` or `reset()` inside `transaction()` or `lock()` | `LogicException` |

A violation is an `Err` only through `execute()`: raised by an `INSERT … RETURNING` read with `fetchOne()`, it
throws, and `ConstraintViolation::from($e)` turns the `PDOException` into the violation (`null` for any other).

`ConstraintViolation::$sqlState` is portable, always of class `23` (`23000`, PostgreSQL's `23505`…); `$driverCode`
tells MySQL's apart (`1062` a duplicate key, `1452` a missing parent row). Its `$message` quotes the offending value,
and `RowNotFound::$params` may hold secrets: log them, and map the error to your own before answering
([Security](/reference/security#database)).

### A repository

In the repository, database errors become the domain's own: callers see `UserNotFound` or `EmailTaken`, never
`RowNotFound` or a SQLSTATE.

```php
/** @return Result<User, UserNotFound> */
public function find(int $id): Result
{
    return $this->db
        ->fetchOne(<<<'SQL'
            SELECT
              *
            FROM
              users
            WHERE 1=1
              AND id = :id
            SQL, ['id' => $id])
        ->map(self::hydrate(...))
        ->mapErr(static fn(RowNotFound $_): UserNotFound => new UserNotFound($id));
}
```

```php
/** @return Result<int, EmailTaken> the new user's id */
public function add(string $email): Result
{
    return $this->db
        ->execute(<<<'SQL'
            INSERT INTO
              users (email)
            VALUES
              (:email)
            SQL, ['email' => $email])
        ->map(fn(): int => $this->db->lastInsertId())
        ->mapErr(static fn(ConstraintViolation $_): EmailTaken => new EmailTaken($email));
}
```

A handler then turns the domain `Err` into a response ([Error handling](/guide/error-handling)).

## Timing queries

To log slow queries, bind a decorator such as
[`TimedDatabase`](https://github.com/plumberphp/plumber/blob/main/packages/database/tests/Support/TimedDatabase.php)
as `DatabaseInterface`: it hands itself to `transaction()` and `lock()`, so their statements are timed too. Its
callback outlives the request in worker mode: keep request data out of it.

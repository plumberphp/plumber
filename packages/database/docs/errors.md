---
description: "What comes back as an Err and what throws: not found, constraint violations, connection loss."
---

# Errors and defects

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

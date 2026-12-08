# Database

The database layer follows the [result-php database recipe](https://nandordudas.github.io/result-php/recipes/database):
a thin PDO wrapper where **expected outcomes are `Result` values** (a missing row, a constraint
violation) and **everything else throws** (bad SQL, a dead server).

## Configure

```php
use NandorDudas\Plumber\Database\Contract\DatabaseInterface;
use NandorDudas\Plumber\Database\Database;
use NandorDudas\Plumber\Database\Driver\MySql;
use NandorDudas\Plumber\Database\Error\InvalidSetting;
use NandorDudas\Plumber\Database\Error\MissingSetting;

$container->set(DatabaseInterface::class, static fn(): DatabaseInterface => new Database(
    MySql::fromEnvironment()->unwrapOrElse(
        static fn(MissingSetting|InvalidSetting $e): never => throw new LogicException(match (true) {
            $e instanceof MissingSetting => "Set {$e->name}.",
            default => "{$e->name} {$e->reason}.",
        }),
    ),
));
```

`fromEnvironment()` returns `Err(MissingSetting)` for an unset variable and `Err(InvalidSetting)` for
one it can't use: a port that isn't 1–65535, or a character that would add a connection parameter
(see [Security](/reference/security#database)). The constructors throw `InvalidArgumentException` for
the latter instead: values in code are a defect, not configuration.

`Database` talks to the server through a driver:

| Driver | Server | Notes |
| --- | --- | --- |
| `Driver\MySql` | MySQL, MariaDB | `fromEnvironment()` reads `DB_HOST`, `DB_PORT` (3306), `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `DB_CHARSET` (`utf8mb4`) |
| `Driver\Postgres` | PostgreSQL | same variables but `DB_CHARSET`, port 5432; `lastInsertId()` needs no sequence name |
| `Driver\Sqlite` | SQLite | `new Sqlite('/path/app.db')`, or `new Sqlite()` in memory for tests; foreign keys enforced |

Each takes its parameters in the constructor too (`new Postgres('app', 'user', $password, host: 'db')`),
with PDO attributes in `options`, merged over `Database::PDO_DEFAULTS`: native prepared statements (no
emulation), associative fetches and no stringified numbers. Exceptions are always on. The connection
opens lazily, on the first query.

### Your own driver

Any PDO driver works: implement `DriverInterface`'s two methods, how to connect and how to recognise a
lost connection (return `false` if the server can't lose one):

```php
use NandorDudas\Plumber\Database\Contract\DriverInterface;
use NandorDudas\Plumber\Database\Database;

final readonly class SqlServer implements DriverInterface
{
    public function __construct(private string $dsn, private string $user, #[\SensitiveParameter] private string $password) {}

    public function connect(): PDO
    {
        return new PDO($this->dsn, $this->user, $this->password, Database::PDO_DEFAULTS);
    }

    public function isConnectionLost(PDOException $e): bool
    {
        return str_starts_with((string) ($e->errorInfo[0] ?? ''), '08');
    }
}
```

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

On PostgreSQL the prepare costs no round trip (pdo_pgsql sends it with the first execute), so the
statement that finds the connection dead throws, and the one after it reconnects. Keep the server's
idle timeouts (`idle_session_timeout`, a pooler's) above the worker's quietest stretch.

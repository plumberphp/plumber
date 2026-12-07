# Database

The database layer follows the [result-php database recipe](https://nandordudas.github.io/result-php/recipes/database):
a thin PDO wrapper where **expected outcomes are `Result` values** (a missing row, a constraint
violation) and **everything else throws** (bad SQL, a dead server).

## Configure

```php
use NandorDudas\Plumber\Database\Contract\DatabaseInterface;
use NandorDudas\Plumber\Database\Database;
use NandorDudas\Plumber\Database\Error\MissingSetting;
use NandorDudas\Plumber\Database\ValueObject\DatabaseConfig;

$container->set(DatabaseInterface::class, static fn(): DatabaseInterface => new Database(
    DatabaseConfig::mysqlFromEnvironment()->unwrapOrElse(
        static fn(MissingSetting $missing): never => throw new LogicException("Set {$missing->name}."),
    ),
));
```

`mysqlFromEnvironment()` reads `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` and
`DB_CHARSET` (default `utf8mb4`). `DatabaseConfig::sqliteInMemory()` is there for tests and scripts.

PDO runs with exceptions on, native prepared statements (no emulation), associative fetches and no
stringified numbers. The connection opens lazily, on the first query.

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

A FrankenPHP worker keeps its connection across requests. When MySQL/MariaDB drops it (`wait_timeout`,
a restart), the next statement fails with "server has gone away". On any lost connection (MySQL errors
2006, 2013 and 4031, or SQLSTATE class `08`) `Database` drops it, so the next query reconnects instead of
failing until the worker restarts. It retries **only the prepare**, once: with server-side prepares (the
default) that is the first round trip on a dead connection, and a statement that never prepared never
ran. A statement that fails while executing may have run before the connection died, so it is never
sent again, and **nothing is retried inside a transaction**, whose earlier statements died with the
connection.

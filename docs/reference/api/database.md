---
description: "Every public type and signature of plumberphp/database, generated from the code."
---

# plumberphp/database API

Generated from the code by `bin/api-surface.php`: every type the package promises
([Versioning](/reference/versioning)), with its public members and the first paragraph of its docblock. What
a type inherits is listed on the page of the type it comes from.

## `Plumber\Database`

### `Database`

Connects lazily, on the first query, through any driver: MySql, Postgres, Sqlite, or your own DriverInterface.

```php
final class Database implements \Plumber\Database\Contract\DatabaseInterface, \Plumber\Database\Contract\ConnectionInterface
{
    public const array PDO_DEFAULTS = […];
    virtual public bool $isConnected;
    public function __construct(Plumber\Database\Contract\DriverInterface $driver);
    public function connect(): void;
    public function disconnect(): void;
    public function reset(): void;
    public function execute(string $sql, array $params = []): Plumber\Result\Result;
    public function query(string $sql, array $params = []): Plumber\Database\Contract\RowsInterface;
    public function fetchOne(string $sql, array $params = []): Plumber\Result\Result;
    public function fetchAll(string $sql, array $params = []): array;
    public function lastInsertId(?string $sequence = null): int;
    public function script(string $sql): void;
    public function transaction(callable $work): Plumber\Result\Result;
    public function lock(string $name, callable $work, int $timeout = 0): Plumber\Result\Result;
}
```

## `Plumber\Database\Contract`

### `ConnectionInterface`

```php
interface ConnectionInterface
{
    abstract virtual public bool $isConnected;
    abstract public function connect(): void;
    abstract public function disconnect(): void;
    abstract public function reset(): void;
}
```

### `DatabaseInterface`

Parameters (`Params`) are a list for `?` placeholders, `[$id, $email]`, or keyed by name for `:name` ones, `['id' => $id, 'email' => $email]` (the colon is optional). Each value is bound with its type: int, float (as a string), string, bool, a backed enum (its value) or null. Parameters that could bind the wrong value throw InvalidArgumentException before anything is sent: mixed list and named keys, an invalid name, a name given twice, a value of another type, a name the statement doesn't have, or (MySQL, PostgreSQL) a placeholder left without a value. SQLite binds a placeholder left without a value as NULL.

```php
interface DatabaseInterface extends \Plumber\Database\Contract\ConnectionInterface
{
    abstract public function execute(string $sql, array $params = []): Plumber\Result\Result;
    abstract public function query(string $sql, array $params = []): Plumber\Database\Contract\RowsInterface;
    abstract public function fetchOne(string $sql, array $params = []): Plumber\Result\Result;
    abstract public function fetchAll(string $sql, array $params = []): array;
    abstract public function lastInsertId(?string $sequence = null): int;
    abstract public function script(string $sql): void;
    abstract public function transaction(callable $work): Plumber\Result\Result;
    abstract public function lock(string $name, callable $work, int $timeout = 0): Plumber\Result\Result;
}
```

### `DriverInterface`

What Database needs from a database server: a connection, and a way to tell a dead connection from a failed statement. Implement it to support another PDO driver; Database handles the rest.

```php
interface DriverInterface
{
    abstract public function connect(): PDO;
    abstract public function isConnectionLost(PDOException $e): bool;
    abstract public function isParameterMismatch(PDOException $e): bool;
    abstract public function tryLock(PDO $pdo, string $name): bool;
    abstract public function unlock(PDO $pdo, string $name): void;
}
```

### `ResettableDriverInterface`

A driver that can clear what a request leaves on the session (settings, locks, subscriptions) without a new connection. Optional: Database::reset() only rolls back for a driver that doesn't implement it.

```php
interface ResettableDriverInterface extends \Plumber\Database\Contract\DriverInterface
{
    abstract public function reset(PDO $pdo): void;
}
```

### `RowsInterface`

A forward-only result set.

```php
interface RowsInterface extends \IteratorAggregate, \Traversable
{
    abstract public function next(): ?Plumber\Database\ValueObject\Row;
    abstract public function all(): array;
    abstract public function close(): void;
}
```

## `Plumber\Database\Driver`

### `MySql`

MySQL and MariaDB, through pdo_mysql. The password is kept in a SensitiveParameterValue, so dumping, logging or serializing the driver never shows it.

```php
final class MySql implements \Plumber\Database\Contract\DriverInterface
{
    virtual public string $dsn;
    virtual public array $attributes;
    public protected(set) readonly string $database;
    public protected(set) readonly string $username;
    public protected(set) readonly string $host;
    public protected(set) readonly int $port;
    public protected(set) readonly string $charset;
    public protected(set) readonly array $options;
    public protected(set) readonly ?string $sslCa;
    public function __construct(
        string $database,
        string $username,
        string $password,
        string $host = 'localhost',
        int $port = 3306,
        string $charset = 'utf8mb4',
        array $options = [],
        ?string $sslCa = null,
    );
    public static function fromEnvironment(?array $env = null): Plumber\Database\Driver\MySql;
    public function connect(): PDO;
    public function isConnectionLost(PDOException $e): bool;
    public function isParameterMismatch(PDOException $e): bool;
    public function tryLock(PDO $pdo, string $name): bool;
    public function unlock(PDO $pdo, string $name): void;
}
```

### `Postgres`

PostgreSQL, through pdo_pgsql. lastInsertId() needs no sequence name: it returns LASTVAL(). The password is kept in a SensitiveParameterValue, so dumping, logging or serializing the driver never shows it.

```php
final class Postgres implements \Plumber\Database\Contract\ResettableDriverInterface, \Plumber\Database\Contract\DriverInterface
{
    virtual public string $dsn;
    virtual public array $attributes;
    public protected(set) readonly ?Plumber\Database\Enum\SslMode $sslMode;
    public protected(set) readonly string $database;
    public protected(set) readonly string $username;
    public protected(set) readonly string $host;
    public protected(set) readonly int $port;
    public protected(set) readonly array $options;
    public protected(set) readonly ?string $sslRootCert;
    public function __construct(
        string $database,
        string $username,
        string $password,
        string $host = 'localhost',
        int $port = 5432,
        array $options = [],
        ?Plumber\Database\Enum\SslMode $sslMode = null,
        ?string $sslRootCert = null,
    );
    public static function fromEnvironment(?array $env = null): Plumber\Database\Driver\Postgres;
    public function connect(): PDO;
    public function isConnectionLost(PDOException $e): bool;
    public function isParameterMismatch(PDOException $e): bool;
    public function tryLock(PDO $pdo, string $name): bool;
    public function unlock(PDO $pdo, string $name): void;
    public function reset(PDO $pdo): void;
}
```

### `Sqlite`

SQLite, through pdo_sqlite: a file, or a private in-memory database (the default) for tests and scripts. Foreign keys are enforced (SQLite leaves them off), so a broken reference is a ConstraintViolation like on a server.

```php
final readonly class Sqlite implements \Plumber\Database\Contract\DriverInterface
{
    public protected(set) readonly string $path;
    public protected(set) readonly array $options;
    public function __construct(string $path = ':memory:', array $options = []);
    public static function fromEnvironment(?array $env = null): Plumber\Database\Driver\Sqlite;
    public function connect(): PDO;
    public function isConnectionLost(PDOException $e): bool;
    public function isParameterMismatch(PDOException $e): bool;
    public function tryLock(PDO $pdo, string $name): bool;
    public function unlock(PDO $pdo, string $name): void;
}
```

## `Plumber\Database\Enum`

### `SslMode`

libpq's sslmode, for the Postgres driver. Only VerifyFull checks that the certificate is the server's: use it in production, with the CA bundle that signed it.

```php
enum SslMode: string
{
    case Disable = 'disable';
    case Allow = 'allow';
    case Prefer = 'prefer';
    case Require = 'require';
    case VerifyCa = 'verify-ca';
    case VerifyFull = 'verify-full';
}
```

## `Plumber\Database\Error`

### `ConstraintViolation`

An integrity constraint failed (SQLSTATE class 23: unique, foreign key, not null, check). Portable across MySQL, PostgreSQL and SQLite, unlike driver error codes: a failed CHECK on MySQL, which has no SQLSTATE of its own for it, comes with the SQLSTATE 23000 of MariaDB.

```php
final readonly class ConstraintViolation implements \JsonSerializable
{
    public protected(set) readonly string $sqlState;
    public protected(set) readonly string $message;
    public protected(set) readonly ?int $driverCode;
    public function __construct(string $sqlState, string $message, ?int $driverCode = null);
    public static function from(PDOException $e): ?Plumber\Database\Error\ConstraintViolation;
    public function jsonSerialize(): array;
}
```

### `LockNotAcquired`

Another connection held the named lock for the whole timeout.

```php
final readonly class LockNotAcquired
{
    public protected(set) readonly string $name;
    public protected(set) readonly int $timeout;
    public function __construct(string $name, int $timeout);
}
```

### `RowNotFound`

The query, for logs and debugging. Its parameters may be secrets (a token, an email): never show them to a client. json_encode() leaves them out, for an Err that is encoded as it is.

```php
final readonly class RowNotFound implements \JsonSerializable
{
    public protected(set) readonly string $sql;
    public protected(set) readonly array $params;
    public function __construct(string $sql, array $params);
    public function jsonSerialize(): array;
}
```

## `Plumber\Database\Exception`

### `InvalidConfiguration`

A driver setting that can't be used: an environment variable that is missing or unusable, or a constructor argument that would change the DSN. $setting names it (`DB_PORT`, `host`). The message says what to fix and never quotes the value, which may be a secret: a boot that can't go on shows it as it is.

```php
final class InvalidConfiguration extends \InvalidArgumentException
{
    public protected(set) readonly string $setting;
    public static function missingVariable(string $name): Plumber\Database\Exception\InvalidConfiguration;
    public static function invalidVariable(string $name, string $reason): Plumber\Database\Exception\InvalidConfiguration;
    public static function missingTls(): Plumber\Database\Exception\InvalidConfiguration;
    public static function invalidArgument(string $parameter, string $reason): Plumber\Database\Exception\InvalidConfiguration;
}
```

## `Plumber\Database\ValueObject`

### `Row`

One fetched row. The typed getters keep `mixed` out of the application: a column that is missing or of another type is a schema mismatch, so it throws (a defect), it isn't an Err. For a nullable column, ask isNull() first. A Row is not a response: map it to a type of your own.

```php
final readonly class Row implements \JsonSerializable
{
    public protected(set) readonly array $columns;
    public function __construct(array $columns);
    public function string(string $column): string;
    public function int(string $column): int;
    public function float(string $column): float;
    public function bool(string $column): bool;
    public function enum(string $column, string $enum): BackedEnum;
    public function isNull(string $column): bool;
    public function jsonSerialize(): never;
}
```

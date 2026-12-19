---
description: "Every public type and signature of plumberphp/redis, generated from the code."
---

# plumberphp/redis API

Generated from the code by `bin/api-surface.php`: every type the package promises
([Versioning](/reference/versioning)), with its public members and the first paragraph of its docblock. What
a type inherits is listed on the page of the type it comes from.

## `Plumber\Redis`

### `Cache`

PSR-16 over Redis. Values are stored as JSON, so a cache holds null, scalars and arrays (an object comes back as an array, or as what its JsonSerializable returned): nothing is ever unserialize()d from Redis. Every key lives under `$prefix`, and clear() removes only those, never the rest of the database.

```php
final readonly class Cache implements \Psr\SimpleCache\CacheInterface
{
    public function __construct(Predis\ClientInterface $redis, string $prefix = 'plumber:cache:');
    public function get(string $key, mixed $default = null): mixed;
    public function set(string $key, mixed $value, DateInterval|int|null $ttl = null): bool;
    public function delete(string $key): bool;
    public function clear(): bool;
    public function getMultiple(iterable $keys, mixed $default = null): iterable;
    public function setMultiple(iterable $values, DateInterval|int|null $ttl = null): bool;
    public function deleteMultiple(iterable $keys): bool;
    public function has(string $key): bool;
}
```

### `Queue`

A reliable job queue on Redis lists. A job is a JobInterface class the container builds, plus a JSON payload it is called with. Keys, for queue `q` and the default prefix `plumber:queue:`:

```php
final readonly class Queue
{
    public function __construct(
        Predis\ClientInterface $redis,
        Psr\Container\ContainerInterface $container,
        Psr\Log\LoggerInterface $logger,
        Plumber\ValueObject\RetryPolicy $retry = new \Plumber\ValueObject\RetryPolicy(),
        string $prefix = 'plumber:queue:',
    );
    public function dispatch(string $job, array $payload = [], string $queue = 'default', int $delayMs = 0): string;
    public function recover(string $queue = 'default'): int;
    public function size(string $queue = 'default'): int;
    public function failed(string $queue = 'default'): array;
    public function run(string $queue = 'default', int $maxJobs = 0, float $idle = 0.0): int;
}
```

### `Redis`

Redis for an app. register() binds, unless the id is already bound, Predis's ClientInterface, the PSR-16 CacheInterface (Cache, keys under `<prefix>cache:`) and Queue (keys under `<prefix>queue:`): bind your own before extend() to replace one. Predis connects on the first command, so a FrankenPHP worker boots without Redis. The client is yours too, for anything else Redis does: counters, locks, rate limits, a key-value store.

```php
final readonly class Redis implements \Plumber\Contract\ExtensionInterface
{
    public function __construct(
        string $dsn = 'redis://127.0.0.1:6379/0',
        Plumber\ValueObject\RetryPolicy $retry = new \Plumber\ValueObject\RetryPolicy(),
        string $prefix = 'plumber:',
    );
    public function register(Plumber\App $app): void;
}
```

## `Plumber\Redis\Exception`

### `InvalidKey`

A cache key PSR-16 forbids (empty, or containing one of &#123;&#125;()/\@:), a bad TTL, or a value that is not JSON.

```php
final class InvalidKey extends \InvalidArgumentException implements \Psr\SimpleCache\InvalidArgumentException, \Psr\SimpleCache\CacheException {}
```

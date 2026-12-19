---
description: "Every public type and signature of plumberphp/rabbitmq, generated from the code."
---

# plumberphp/rabbitmq API

Generated from the code by `bin/api-surface.php`: every type the package promises
([Versioning](/reference/versioning)), with its public members and the first paragraph of its docblock. What
a type inherits is listed on the page of the type it comes from.

## `Plumber\RabbitMq`

### `Connection`

One lazily opened AMQP connection and channel, shared by everything the extension binds. Nothing connects at boot, so a FrankenPHP worker starts without a broker; a dropped connection is reopened by the next call.

```php
final class Connection
{
    public function __construct(Plumber\RabbitMq\ValueObject\Config $config);
    public function close(): void;
}
```

### `EventPublisher`

A PSR-14 listener that publishes the event to the durable topic exchange `plumber.events`, so other services (or this one, in another process) can react: `$events->listen(UserRegistered::class, EventPublisher::class)`. The routing key is the class name with dots (`App.User.UserRegistered`); the body is `{"event", "data"}`, where data is jsonSerialize() or the public properties.

```php
final readonly class EventPublisher
{
    public const string EXCHANGE = 'plumber.events';
    public function __construct(Plumber\RabbitMq\Connection $connection);
    public function __invoke(object $event): void;
}
```

### `Jobs`

Puts jobs on durable queues. A job is a JobInterface class the container builds, plus a JSON payload it is called with; the message is persistent, so it survives a broker restart. A delayed job waits in `<queue>.delay.<ms>`: a delay rounds up to 100 ms below a second, to the whole second above.

```php
final readonly class Jobs
{
    public function __construct(Plumber\RabbitMq\Connection $connection);
    public function dispatch(string $job, array $payload = [], string $queue = 'default', int $delayMs = 0): string;
}
```

### `RabbitMq`

RabbitMQ for an app: jobs (Jobs to dispatch, Worker to run them, with retries and a dead queue) and events (EventPublisher, Subscriber) over one lazily opened connection. register() binds Connection, Jobs and Worker, each unless the id is already bound: bind your own before extend() to replace one (EventPublisher and Subscriber autowire from Connection). Nothing connects until one is used.

```php
final readonly class RabbitMq implements \Plumber\Contract\ExtensionInterface
{
    public function __construct(
        Plumber\RabbitMq\ValueObject\Config|string $config,
        Plumber\ValueObject\RetryPolicy $retry = new \Plumber\ValueObject\RetryPolicy(),
    );
    public function register(Plumber\App $app): void;
}
```

### `Subscriber`

The other end of EventPublisher: a durable queue of your own, bound to `plumber.events` by a routing key pattern (`App.User.*`, `#` for all), and a loop handing each event to a callback. An event that cannot be decoded, or whose callback throws, is parked in `<queue>.failed` and the loop goes on.

```php
final readonly class Subscriber
{
    public function __construct(Plumber\RabbitMq\Connection $connection);
    public function run(
        string $queue,
        string $bindingKey,
        Closure $handler,
        int $maxEvents = 0,
        float $idle = 0.0,
    ): int;
}
```

### `Worker`

Runs jobs from a queue, one at a time. A job that throws is retried as $retry says (by default 3 runs in all, 1 s then 2 s apart, see RetryPolicy), then parked in `<queue>.failed`; the worker keeps going. A job the broker redelivers (the worker died mid-run: out of memory, a kill, a deploy) counts as one run that failed, and is retried or parked the same way instead of being run again at once. Jobs come from the container on every run, so they may take services as constructor arguments; a message naming a class that is not a JobInterface is parked before the container builds anything. Retries and parked copies go to the queue the worker reads, never to the one a message names.

```php
final readonly class Worker
{
    public function __construct(
        Plumber\RabbitMq\Connection $connection,
        Psr\Container\ContainerInterface $container,
        Psr\Log\LoggerInterface $logger,
        Plumber\ValueObject\RetryPolicy $retry = new \Plumber\ValueObject\RetryPolicy(),
    );
    public function run(string $queue = 'default', int $maxJobs = 0, float $idle = 0.0): int;
}
```

## `Plumber\RabbitMq\Exception`

### `PublishRefused`

The broker nacked a published message (a queue at its length limit with reject-publish, for example).

```php
final class PublishRefused extends \RuntimeException {}
```

## `Plumber\RabbitMq\ValueObject`

### `Config`

Where the broker is and how to log in. The password is kept in a SensitiveParameterValue, read through password(): dumping, exporting or logging a Config never shows it, and serializing one throws.

```php
final readonly class Config
{
    public const int DEFAULT_PORT = 5672;
    public const int TLS_PORT = 5671;
    public protected(set) readonly string $host;
    public protected(set) readonly string $user;
    public protected(set) readonly int $port;
    public protected(set) readonly string $vhost;
    public protected(set) readonly bool $tls;
    public protected(set) readonly int $heartbeat;
    public function __construct(
        string $host,
        string $user,
        string $password,
        int $port = self::DEFAULT_PORT,
        string $vhost = '/',
        bool $tls = false,
        int $heartbeat = 0,
    );
    public static function fromDsn(string $dsn): Plumber\RabbitMq\ValueObject\Config;
    public function password(): string;
}
```

---
description: "plumberphp/redis: a PSR-16 cache, a reliable at-least-once job queue with delays and retries, and the Predis client for counters, locks and key-value data."
---

# Redis

`plumberphp/redis` binds [Predis](https://github.com/predis/predis) (pure PHP, no PHP extension) and puts a PSR-16
cache and a job queue on it. Predis connects on the first command, so a FrankenPHP worker boots without Redis.

```sh
composer require plumberphp/redis
```

```php
use Plumber\Redis\Redis;
use Plumber\ValueObject\RetryPolicy;

$app->extend(new Redis(
    'redis://:secret@redis:6379/0',
    new RetryPolicy(maxAttempts: 5, backoffMs: 2_000, maxBackoffMs: 600_000),
));
```

`extend()` binds `Predis\ClientInterface`, `Psr\SimpleCache\CacheInterface` (a `Cache`) and `Queue`, each unless you
bound it first. Every key starts with `prefix:` (`plumber:` by default): two apps sharing a database need two,
`new Redis($dsn, prefix: 'shop:')`.

## Cache

```php
$cache = $app->container->get(Psr\SimpleCache\CacheInterface::class);

$cache->set('user.42', ['name' => 'Ada'], 300);        // seconds, or a DateInterval
$cache->get('user.42');                                // ['name' => 'Ada']
```

Values are stored as JSON (an object comes back as an array). Nothing is `unserialize()`d from Redis, so a poisoned
key can't instantiate classes, and a value that isn't valid JSON reads as a miss. Keys follow PSR-16 (none of
`{}()/\@:`). `clear()` removes only `<prefix>cache:`, never the rest of the database.

## Queue

A job is a class that implements `Plumber\Contract\JobInterface` (`__invoke(array $payload): void`), built by the
container, as with [RabbitMQ](/rabbitmq/): the two packages are interchangeable behind your own port.

```php
$queue = $app->container->get(Queue::class);

$queue->dispatch(SendInvoice::class, ['order' => 42], queue: 'mail', delayMs: 0);
$queue->run('mail', maxJobs: 1_000);           // bin/queue-worker.php, a separate process
```

`dispatch()` refuses any other class.

Per queue `q` it keeps `plumber:queue:q` (waiting), `:processing` (the job being run, removed when the handler
finishes), `:delayed` (a sorted set by due time) and `:failed` (jobs out of attempts, with the error:
`$queue->failed('q')`; the newest 10,000, so a flood of failures can't fill Redis). An entry keeps the job's payload,
or the unreadable entry, whole: queue an id rather than a document, and read `failed()`, which loads them all, from a
tool rather than a request.

- **At least once.** A crash after the handler and before removal runs the job again: make handlers idempotent.
- **Recovery.** After a crash, call `$queue->recover('q')` once at start-up to put the half-done job back, with one
  worker per queue only: it can't tell a dead worker's job from a live one's. The crash counts as an attempt.
- **Retries.** A failing job is retried as the `RetryPolicy` says: after `backoffMs`, then twice as long each time,
  capped at `maxBackoffMs`, up to `maxAttempts` runs, then moved to `failed`. The default: 3 runs, 1 s then 2 s apart.
- **Trust.** Whoever can write to the queue runs any job class with any payload: give producers and workers their
  own Redis credentials. An entry the worker can't run or write back (not an envelope, a negative attempt count, a
  number JSON can't hold) goes to `failed` as `{raw, error}`, unrun.

Choose RabbitMQ for several consumers per message or routing; Redis when you already run it and one worker pool per
queue is enough.

## The client

For counters, locks (`set $key $token NX PX 30000`) and rate limits, use `Predis\ClientInterface` from the container.
There is no wrapper over it. Keep your own keys out of the prefix.

## Worker mode

A FrankenPHP worker serves every request over one connection, so what a request leaves on it reaches the next: after
a bare `multi()` every read answers `QUEUED`, after `select(9)` the next `dispatch()` lands where no worker reads.
Register `ResetConnection` before any other outer middleware, an extension's included: the first registered runs
outermost, so its reset comes after everything else the request ran.

```php
use Plumber\Redis\Middleware\ResetConnection;

$app->outerMiddleware(ResetConnection::class);
```

Once the connection is open, every request ends with `DISCARD`, `UNWATCH`, `SELECT` (the DSN's database) and an
`ECHO` that proves the replies are in step, in one round trip. It drops a connection it can't vouch for (subscribed,
a reply out of step, a cluster or replication client): the next command reconnects. The Redis user needs those four
commands, or every request reconnects. The queue worker does the same after every job; the RabbitMQ worker and
`Subscriber`, or a loop of your own, don't: there a job gets the client as the last one left it, so end a job that
may leave state with `$client->disconnect()` in a `finally`.

It doesn't undo `AUTH`, `HELLO` or `CLIENT` commands. Open transactions with `$client->transaction(fn)`, which
discards one whose callback throws; put the database in the DSN, never `select()`; give pub/sub a client of its own.

A DSN asking for a persistent connection (`persistent=1`) throws: that socket outlives the request, under php-fpm
too, and a request that ends in `exit()` or a fatal error never gets its reset.

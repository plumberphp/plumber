---
name: plumber-redis
description: Adds a PSR-16 cache, a job queue and Redis access to a Plumber PHP app with plumberphp/redis. Use when registering the Redis extension in bootstrap.php, caching with CacheInterface, dispatching or running queued jobs, using Redis for counters, locks and rate limits, or keeping its connection clean between requests in a FrankenPHP worker.
metadata:
  author: Nandor Dudas
  version: '2026.12.19'
---

# plumber-redis

`composer require plumberphp/redis` (Predis, no PHP extension). Namespace `Plumber\Redis`. Guide: https://plumberphp.dev/redis/

```php
// bootstrap.php; RetryPolicy (Plumber\ValueObject) and prefix are shown with their defaults
$app->extend(new Redis(
    'redis://:pass@host:6379/0',
    new RetryPolicy(maxAttempts: 3, backoffMs: 1_000, maxBackoffMs: 3_600_000),
    prefix: 'plumber:',
));
```

It binds `Predis\ClientInterface`, `Psr\SimpleCache\CacheInterface` and `Queue` with `fallback()`: bind your own
before `extend()`. The connection is lazy. Two apps on one database need two prefixes.

- **Cache**: inject `CacheInterface` (`$cache->set('user.1', ['name' => 'Ada'], 300)`, `get()`, `has()`, `delete()`).
  Values are JSON (null, scalars, arrays; objects come back as arrays); a stored value that is not JSON reads as
  a miss. Keys may not contain `{}()/\@:`. `clear()` clears only `<prefix>cache:`.
- **Queue**: a job implements `Plumber\Contract\JobInterface` (`__invoke(array $payload): void`, built by the
  container; name the payload's shape with a `@var` inside), is idempotent (delivery is at least once) and throws
  to fail. `dispatch()` throws `InvalidArgumentException` for any other class.

```php
$app->container->make(Queue::class)->dispatch(SendInvoice::class, ['order' => 7], 'mail', delayMs: 0);

// worker.php, its own process: one worker per queue
$queue = (require __DIR__ . '/bootstrap.php')->container->make(Queue::class);
$queue->recover('mail');                 // at start-up: jobs a crashed worker left behind
$queue->run('mail', maxJobs: 1_000);     // then restart the process now and then
```

- A failing job retries as the `RetryPolicy` says (`backoffMs`, doubling, capped at `maxBackoffMs`), then is parked in
  `failed`: read it with `$queue->failed('mail')` (it keeps the newest 10,000, payloads whole, and loads them all: queue ids, not documents). A crash counts as an attempt, so a job that keeps killing its
  worker ends in `failed`. An entry that is not a job envelope (a negative attempt count and a number JSON can't
  hold included), or names a class that is not a job, is parked as `{raw, error}` before the container builds
  anything. Whoever can write to the queue runs any job with any payload: producers and workers get their own Redis
  credentials.
- **Anything else** (counters, locks, rate limits): inject `ClientInterface`, and keep your keys out of the prefix.
- **Worker mode** (FrankenPHP): one connection serves every request, so register
  `$app->outerMiddleware(Plumber\Redis\Middleware\ResetConnection::class)` before any other outer middleware (an
  extension's included: the first registered runs outermost). Once the connection is open, each request ends with
  it discarding an open `MULTI`, unwatching and selecting the DSN's database again, in one round trip; it drops a
  connection it can't vouch for (subscribed, replies out of step). The queue worker does the same after every job;
  the RabbitMQ worker and `Subscriber` don't, so a job there that may leave state ends with `$client->disconnect()`
  in a `finally`. Still: open transactions
  with `$client->transaction(fn)`, never a bare `multi()`; put the database in the DSN, never `select()`; give
  pub/sub its own client; never send `AUTH`, `HELLO` or `CLIENT` on the shared one. `persistent=1` in the DSN
  throws: that socket outlives the request, and a request that dies (`exit()`, a fatal error) skips the reset.

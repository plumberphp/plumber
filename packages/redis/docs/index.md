---
description: "plumberphp/redis: a PSR-16 cache, a reliable at-least-once job queue with delays and retries, and the Predis client for counters, locks and key-value data."
---

# Redis

`plumberphp/redis` binds [Predis](https://github.com/predis/predis) (pure PHP, no extension) and puts two things on
it: a PSR-16 cache and a job queue. Predis connects on the first command, so a FrankenPHP worker boots without
Redis.

```sh
composer require plumberphp/redis
```

```php
use Plumber\Redis\Redis;

$app->extend(new Redis('redis://:secret@redis:6379/0', maxAttempts: 5, backoffMs: 2_000, maxBackoffMs: 600_000));
```

Bound unless you bound it first: `Predis\ClientInterface` and `Psr\SimpleCache\CacheInterface` (a `Cache`). Always
bound: `Queue`.

## Cache

```php
use Psr\SimpleCache\CacheInterface as SimpleCache;

$cache = $app->container->get(SimpleCache::class);

$cache->set('user:42', ['name' => 'Ada'], 300);        // seconds, or a DateInterval
$cache->get('user:42');                                // ['name' => 'Ada']
$cache->getMultiple(['a', 'b'], default: null);
```

Values are stored as **JSON**: null, scalars and arrays (an object comes back as an array, or as its
`jsonSerialize()`). Nothing is ever `unserialize()`d from Redis, so a poisoned key cannot instantiate classes.
A stored value that is not valid JSON (written by something else) reads as a miss: `get()` returns the default.
Keys follow PSR-16 (no `{}()/\@:`; use `.` or `_` as separators). Everything lives under the prefix
`plumber:cache:`, and `clear()` removes only that prefix, never the rest of the database.

## Queue

```php
$queue = $app->container->get(Queue::class);

$queue->push(SendInvoice::class, ['order' => 42], queue: 'mail', delayMs: 0);
$queue->work('mail', maxJobs: 1_000);           // bin/worker.php, a separate process
```

The handler is an invokable class (`__invoke(array $payload)`) built by the container, as with
[RabbitMQ](/rabbitmq/): the two packages are interchangeable behind your own port.

| Key (queue `q`) | Holds |
| --- | --- |
| `plumber:queue:q` | waiting jobs, first in first out |
| `plumber:queue:q:processing` | the job being run; it leaves only when the handler finishes |
| `plumber:queue:q:delayed` | a sorted set of delayed jobs and retries, by due time |
| `plumber:queue:q:failed` | jobs out of attempts, with the error (`$queue->failed('q')`) |

- **At least once.** A crash after the handler and before removal runs the job again: make handlers idempotent.
- After a crash, call `$queue->recover('q')` once at start-up to put the half-done job back. Only do that with one
  worker per queue: it cannot tell a dead worker's job from a live one's. The crash counts as an attempt, so a job
  that kills its worker every time ends in `failed` after `maxAttempts` runs instead of blocking the queue; the
  return value is the jobs put back (those out of attempts are not counted).
- A failing job is retried after `backoffMs << (attempt - 1)` (1 s, 2 s, 4 s … by default; the shift stops at 20),
  capped at `maxBackoffMs` (an hour by default), up to `maxAttempts` runs, then moved to `failed`.
- An entry that is not a job envelope is logged and parked in `failed` as `{raw, error}`; `recover()` hands it back to the worker, which parks it, so it never loops.

Choose RabbitMQ over this when you need several consumers per message (events fan-out), routing, per-message
acknowledgements across many workers, or broker-side persistence guarantees; Redis when you already run it and the
workload is one worker pool per queue.

## Database and everything else

Redis as a store is the client: `$app->container->get(Client::class)` (`Predis\ClientInterface as Client`) gives counters (`incr`), locks
(`set $key $token NX PX 30000`), rate limits, sessions, sorted sets. There is deliberately no wrapper over it: a
wrapper would only hide commands. Keep your own keys out of `plumber:`.

## Running the tests

The feature tests need a server and are skipped without one:

```sh
docker compose -f compose.services.yaml up -d --wait   # Redis on 127.0.0.1:56379, RabbitMQ on 55672
composer test
docker compose -f compose.services.yaml down -v
```

Set `REDIS_URL` to use another server. The tests use database 15 and unique key prefixes, and clean up after
themselves.

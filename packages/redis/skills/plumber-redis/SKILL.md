---
name: plumber-redis
description: Adds a PSR-16 cache, a job queue and Redis access to a Plumber PHP app with plumberphp/redis. Use when registering the Redis extension in bootstrap.php, caching with CacheInterface, dispatching or running queued jobs, or using Redis for counters, locks and rate limits.
metadata:
  author: Nandor Dudas
  version: '2026.12.12'
---

# plumber-redis

`composer require plumberphp/redis` (Predis, no extension). Namespace `Plumber\Redis`. Guide: https://plumberphp.dev/redis/

1. **Register**: `$app->extend(new Redis('redis://:pass@host:6379/0', maxAttempts: 3, backoffMs: 1_000));`
   Binds `Predis\ClientInterface`, `Psr\SimpleCache\CacheInterface` (unless bound) and `Queue`. Lazy connection.
2. **Cache**: inject `CacheInterface`. Values are JSON (null, scalars, arrays; objects come back as arrays).
   Keys: no `{}()/\@:`. `clear()` only clears the `plumber:cache:` prefix.
3. **Queue**: `$queue->push(Handler::class, $payload, 'q', delayMs: 0)`; worker process: `$queue->work('q', maxJobs: 1000)`.
   Handler is an invokable `__invoke(array $payload)`, idempotent (at-least-once). Failed jobs: `$queue->failed('q')`.
4. **Crash recovery**: `$queue->recover('q')` at start-up, one worker per queue only.
5. **Anything else** (counters, locks, rate limits): inject `ClientInterface`; keep your keys out of `plumber:`.

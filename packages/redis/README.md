# plumberphp/redis

Redis for [Plumber PHP](https://plumberphp.dev), on [Predis](https://github.com/predis/predis) (no PHP extension):
a **PSR-16 cache**, a **reliable job queue** and the client itself for counters, locks and key-value data.

```sh
composer require plumberphp/redis
```

It needs PHP 8.5, `plumberphp/core` and Redis 6.2 or later (the queue moves jobs with `BLMOVE`). Predis is plain
PHP: no PHP extension.

```php
use Plumber\{Redis\Middleware\ResetConnection, Redis\Queue, Redis\Redis};
use Psr\SimpleCache\CacheInterface as SimpleCache;

$app->extend(new Redis('redis://redis:6379/0'));
$app->outerMiddleware(ResetConnection::class); // worker mode: no MULTI or SELECT reaches the next request

$cache = $app->container->get(SimpleCache::class);
$cache->set('user.42', ['name' => 'Ada'], 300);

$app->container->get(Queue::class)->dispatch(SendInvoice::class, ['order' => 42]); // a JobInterface class
// in bin/queue-worker.php: $app->container->get(Queue::class)->run('default');
```

Documentation: [Plumber PHP → Redis](https://plumberphp.dev/redis/). Agent skill: `skills/plumber-redis`.

This is a read-only split of [plumberphp/plumber](https://github.com/plumberphp/plumber) (`packages/redis`).
Issues and pull requests go there.

# plumberphp/redis

Redis for [Plumber PHP](https://plumberphp.dev), on [Predis](https://github.com/predis/predis) (no PHP extension):
a **PSR-16 cache**, a **reliable job queue** and the client itself for counters, locks and key-value data.

```sh
composer require plumberphp/redis
```

```php
use Plumber\Redis\Queue;
use Plumber\Redis\Redis;
use Psr\SimpleCache\CacheInterface as SimpleCache;

$app->extend(new Redis('redis://redis:6379/0'));

$cache = $app->container->get(SimpleCache::class);
$cache->set('user:42', ['name' => 'Ada'], 300);

$app->container->get(Queue::class)->push(SendInvoice::class, ['order' => 42]);
// in bin/worker.php: $app->container->get(Queue::class)->work('default');
```

Documentation: [Plumber PHP → Redis](https://plumberphp.dev/redis/). Agent skill: `skills/plumber-redis`.

This is a read-only split of [plumberphp/plumber](https://github.com/plumberphp/plumber) (`packages/redis`).
Issues and pull requests go there.

---
description: "plumberphp/frankenphp: the FrankenPHP worker runtime. Boot once, serve many requests."
---

# FrankenPHP worker runtime

```sh
composer require plumberphp/frankenphp
```

```php [worker.php]
use Plumber\FrankenPhp\FrankenPhpWorkerRuntime;

$app = require __DIR__ . '/bootstrap.php';

new FrankenPhpWorkerRuntime(maxRequests: 10_000)->run($app); // restart the worker every 10k requests; 0 = never
```

`run()` only works in a script FrankenPHP loads as a worker (it calls `frankenphp_handle_request()`). Anywhere
else (php-fpm, the built-in server, the CLI) it throws a `LogicException` that says so; in classic mode use the
SAPI runtime from [runtimes](/guide/runtimes).

worker.php boots the app once per worker; the runtime then serves requests from it in a loop. It builds each
request and sends each response with core's public building blocks, see [runtimes](/guide/runtimes); the
`requests:` and `emitter:` constructor arguments replace them (`ServerRequestCreator`, `EmitterInterface`).

## maxRequests

`maxRequests` is `0` (the default: the worker runs until FrankenPHP stops it) or a positive number; a
negative one throws an `InvalidArgumentException`.

A finite value is a safety net against slow leaks. After that many requests `run()` returns, the worker script
ends and FrankenPHP starts it again, so the fresh boot releases whatever grew in memory (statics, caches, a
leaking extension). The price is one boot per restart. This page uses `10_000`; lower it if worker memory
climbs between restarts, and fix the leak rather than relying on the restart.

## Worker mode

Which script FrankenPHP runs as a worker is a deployment decision. The production image sets:

```caddyfile
# docker/caddy/worker.caddyfile, imported inside php_server {}
worker {
    file /var/www/html/example/worker.php
    match *
}
```

What changes in worker mode:

- the container, router and compiled route tables are built once and reused;
- `set()` services live across requests, so per-request state belongs on the request;
- database connections persist, see [long-lived workers](/database/#long-lived-workers);
- [far less work per request](/reference/benchmarks#a-whole-request) than booting the app for each one.


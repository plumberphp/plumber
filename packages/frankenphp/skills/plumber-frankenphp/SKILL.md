---
name: plumber-frankenphp
description: Runs Plumber PHP apps as FrankenPHP workers with plumberphp/frankenphp (boot once, serve many). Use when writing worker.php or the Caddy worker config, choosing maxRequests, or reviewing whether services, middleware, statics and caches are safe across requests in worker mode.
metadata:
  author: Nandor Dudas
  version: '2026.12.08'
---

# plumber-frankenphp

```php
// worker.php
use Plumber\FrankenPhp\FrankenPhpWorkerRuntime;

$app = require __DIR__ . '/bootstrap.php';

new FrankenPhpWorkerRuntime(maxRequests: 10_000)->run($app); // restart every 10k requests; 0 = never
```

```caddyfile
# inside php_server {}
worker {
    file /var/www/html/worker.php
    match *
}
```

`run()` outside a FrankenPHP worker (php-fpm, the built-in server, the CLI) throws a `LogicException`; use
`Plumber\Runtime\SapiRuntime` there and in classic FrankenPHP.

## maxRequests

- `0` (the default) never recycles the worker: it runs until FrankenPHP stops it.
- A finite value is a safety net against slow leaks: after that many requests the worker script ends and
  FrankenPHP starts a fresh one (one more `bootstrap.php` run), releasing whatever grew. These docs use
  `10_000`; lower it if worker memory climbs between restarts.
- A negative value throws `InvalidArgumentException`. The restart does not replace fixing the leak.

## Worker mode

With `FrankenPhpWorkerRuntime` the app boots once and serves many requests, so every object built
once is **long-lived**:

- `set()` services, middleware instances and the router live across requests. Per-request state (the
  current user, a request id) goes on the request: `$request->withAttribute(…)` in middleware, read in
  the handler.
- Properties of long-lived objects hold configuration and collaborators, never request data.
- Static properties and caches grow for the worker's lifetime: bound them by keys from code.
- Database connections persist; plumberphp/database reconnects after a lost connection (see the plumberphp/database
  skill).

Guide: https://plumberphp.dev/frankenphp/

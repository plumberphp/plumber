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

`run()` only works in a script FrankenPHP loads as a worker (it calls `frankenphp_handle_request()`); in
classic mode use the SAPI runtime from [runtimes](/guide/runtimes). The runtime boots the app once per worker, then serves requests in a loop. It builds each request and
sends each response with core's public building blocks, see [runtimes](/guide/runtimes).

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
- [about three times the throughput](/reference/benchmarks#a-whole-request) of booting per request.


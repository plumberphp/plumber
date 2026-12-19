---
description: "plumberphp/frankenphp: run a Plumber app as a FrankenPHP worker: the worker script, the Caddy config, maxRequests and what happens when a request fails."
---

# FrankenPHP worker runtime

A FrankenPHP worker is a PHP process that FrankenPHP starts once and keeps alive. It runs `bootstrap.php` one time,
then serves request after request from the same memory, which costs [far less](/reference/benchmarks#a-whole-request)
than booting for every request. `FrankenPhpWorkerRuntime` is the loop that runs inside a worker. The rules your code
must follow, and classic mode versus worker mode, are on [Worker mode](/guide/worker-mode).

```sh
composer require plumberphp/frankenphp
```

## Set it up

Two files: the worker script, and the Caddy config that tells FrankenPHP to run it.

```php [worker.php]
use Plumber\App;
use Plumber\FrankenPhp\FrankenPhpWorkerRuntime;

/** @var App $app */
$app = require __DIR__ . '/bootstrap.php';

$app->run(new FrankenPhpWorkerRuntime(maxRequests: 10_000));
```

```caddyfile
# inside php_server {}
worker {
    file /var/www/html/worker.php
    match *
}
```

`match *` sends every request that is not a static file to the worker. Caddy picks the worker script, not the app:
the production image does it in `docker/caddy/worker.caddyfile` (see [Deployment](/guide/deployment)).

Per request the runtime builds a PSR-7 request from the superglobals, passes it to the app, sends the response and
runs `gc_collect_cycles()`. The optional `requests:` and `emitter:` arguments replace core's `ServerRequestCreator`
and `SapiEmitter`; `$app->run()` hands the runtime the app's logger.

## When a request fails

| What fails | The client gets | The worker |
| --- | --- | --- |
| A handler or middleware throws | `500 {"error":"Internal Server Error"}` from `ErrorMiddleware`; the exception is logged | keeps serving |
| Something outside the app's error handling: the pipeline can't be built, or sending fails | a bare `500` from `LastResort`; a `critical` record to the app's logger, or one `[plumber] …` line to `error_log` | keeps serving |

A broken binding is the usual `LastResort` case, and it fails every request the same
way until you fix it and restart:

```php
$container->set(LoggerInterface::class, static fn() => throw new LogicException('LOG_FILE is not set'));
```

```text
[plumber] LogicException: LOG_FILE is not set in /app/bootstrap.php:8
```

## maxRequests

`maxRequests` is `0` (the default: run until FrankenPHP stops the worker) or a positive number; a negative one throws
`InvalidArgumentException`. After that many requests `run()` returns and FrankenPHP starts the worker again, so the
fresh boot releases whatever grew. Lower it if memory climbs, and fix the leak rather than rely on the restart.

Outside a worker (php-fpm, the built-in server, the CLI) `run()` throws a `LogicException`: use
`Plumber\Runtime\SapiRuntime` there.

## Slow clients

A worker thread serves one request at a time, and a client that sends its body slowly holds it until the last byte
arrives. Facing the internet, a worker pool needs a proxy that buffers whole requests in front. Without one, bound the
body before PHP reads it and give FrankenPHP a `max_threads` above the threads it starts:
[Slow clients](/guide/worker-mode#slow-clients).

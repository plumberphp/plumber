---
description: "SapiRuntime and the FrankenPHP worker runtime, worker mode, emitters, writing your own runtime."
---

# Runtimes

The app is a PSR-15 handler; a runtime feeds it requests and emits the responses. The entry script
picks one. Nothing in the app checks which environment it is in.

| Runtime | Package | Use with | Boot |
|---|---|---|---|
| `SapiRuntime` | core | php-fpm, mod_php, the built-in server, FrankenPHP without a worker | once per request |
| `FrankenPhpWorkerRuntime` | [`plumber-frankenphp`](https://github.com/nandordudas/plumber-frankenphp) | a FrankenPHP worker script | once per worker, then a request loop |

::: code-group

```php [public/index.php]
use NandorDudas\Plumber\Runtime\SapiRuntime;

$app = require __DIR__ . '/../bootstrap.php';

new SapiRuntime()->run($app);
```

```php [worker.php]
// composer require nandordudas/plumber-frankenphp
use NandorDudas\Plumber\FrankenPhp\FrankenPhpWorkerRuntime;

$app = require __DIR__ . '/bootstrap.php';

new FrankenPhpWorkerRuntime(maxRequests: 10_000)->run($app); // restart the worker every 10k requests; 0 = never
```

:::

Both runtimes build the request with `ServerRequestCreator::fromGlobals()`, which never throws on client
input (a malformed Host falls back to `SERVER_NAME`, then `localhost`), and send it with `SapiEmitter`.
Both have a last guard: a failure outside the app's own error handling, such as a misconfigured
container, is logged and answered with a bare 500, and in worker mode never takes the worker down.

<ArchifyDiagram name="runtimes" title="Classic vs worker runtime" :height="320" />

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
- database connections persist, see [long-lived workers](./database#long-lived-workers);
- [about three times the throughput](/reference/benchmarks#a-whole-request) of booting per request.

## The emitter

`SapiEmitter` sends headers (`Set-Cookie` never folded), the status line, then the body in 8 KiB chunks.
It leaves message framing to the server: `Transfer-Encoding` is dropped, and bodiless responses (1xx,
204, 205, 304) get no body and, except 304, no `Content-Length`. It refuses to run once headers were
sent.

## Your own runtime

A runtime implements `RuntimeInterface`: one method, `run(RequestHandlerInterface $handler): void`.
Core's building blocks are public, so a runtime for another server is a few lines over them:

| Piece | Does |
|---|---|
| `ServerRequestCreator::fromGlobals()` | builds the PSR-7 request from the superglobals, never throwing on client input |
| `SapiEmitter` | sends the response through the SAPI (`header()`, `echo`) |
| `LastResort::serve(Closure)` | runs one request; whatever escapes the app is logged and answered with a bare 500 |

```php
use NandorDudas\Plumber\Http\ServerRequestCreator;
use NandorDudas\Plumber\Runtime\Contract\RuntimeInterface;
use NandorDudas\Plumber\Runtime\LastResort;
use NandorDudas\Plumber\Runtime\SapiEmitter;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class LoopRuntime implements RuntimeInterface
{
    public function run(RequestHandlerInterface $handler): void
    {
        while (next_request()) { // your server's "wait for the next request" call
            LastResort::serve(function () use ($handler): void {
                new SapiEmitter()->emit($handler->handle(new ServerRequestCreator()->fromGlobals()));
            });
        }
    }
}
```

`LastResort` answers through `http_response_code()`, so it suits SAPI-based servers. A server that
hands you PSR-7 objects instead (no superglobals, no SAPI output) needs its own guard that sends a 500
through the server's API. [`plumber-frankenphp`](https://github.com/nandordudas/plumber-frankenphp/blob/main/src/FrankenPhpWorkerRuntime.php)
is a complete example in about fifty lines; see [Packages](./packages) for publishing one.

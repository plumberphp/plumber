---
description: "SapiRuntime and the FrankenPHP worker runtime: how the entry script picks one, maxRequests, the last-resort 500, worker-mode pitfalls, emitters, and writing your own runtime."
---

# Runtimes

The `App` is a PSR-15 request handler: it takes a request and returns a response. It does not read
`$_SERVER` or print anything. A **runtime** does that part: it builds each request from the PHP
superglobals, calls the app, and sends the response to the client. The entry script picks the runtime, and
nothing in the app checks which one it is.

| Runtime | Package | Use with | Boot |
|---|---|---|---|
| `SapiRuntime` | core | php-fpm, mod_php, the built-in server, FrankenPHP without a worker | once per request |
| `FrankenPhpWorkerRuntime` | [`plumberphp/frankenphp`](/frankenphp/) | a FrankenPHP worker script | once per worker, then a request loop |

"Boot" is everything `bootstrap.php` does: building the container, the routes and the middleware list.
`SapiRuntime` serves one request and the process ends, so it boots every time. The worker runtime boots once
and then serves many requests from the same process.

::: code-group

```php [public/index.php]
use Plumber\Runtime\SapiRuntime;

$app = require __DIR__ . '/../bootstrap.php';

new SapiRuntime()->run($app);
```

```php [worker.php]
// composer require plumberphp/frankenphp
use Plumber\FrankenPhp\FrankenPhpWorkerRuntime;

$app = require __DIR__ . '/bootstrap.php';

new FrankenPhpWorkerRuntime(maxRequests: 10_000)->run($app); // restart the worker every 10k requests; 0 = never
```

:::

<ArchifyDiagram name="runtimes" title="Classic vs worker runtime" :height="320" />

Both runtimes build the request with `new ServerRequestCreator()->fromGlobals()` and send the response with
`SapiEmitter`; the constructor arguments `requests:` and `emitter:` replace either, and the worker runtime also takes `logger:` (a PSR-3 logger for worker failures). `fromGlobals()` never
throws on client input: an unusable `Host` header falls back to `SERVER_NAME`, then to `localhost`; an
unusable request target falls back to `/`; invalid header bytes and a malformed `$_FILES` are dropped.

## When something outside the app fails

The app turns every failure inside it into a JSON error response (`ErrorMiddleware`). What it cannot catch is
a failure around it: a container that cannot build the pipeline, or an emitter that cannot send.
Both runtimes wrap each request in `LastResort::serve()` for that case. It writes one line to the error log
and answers with a bare 500 (without the headers the failed request set), so one bad request does not take a worker down:

```
[plumber] RuntimeException: Headers were already sent in /var/www/html/public/index.php:12. in /var/www/html/vendor/plumberphp/core/src/Runtime/SapiEmitter.php:43
```

See [Error handling](/guide/error-handling) for PHP warnings, deprecations and fatal errors.

The line holds the exception class, its message (control characters escaped) and where it was thrown. The
example is the common case: something printed output before the runtime emitted, such as a stray `echo` or
a space before `<?php`, and the message names that file and line. When headers are already sent,
`LastResort` can only log: it cannot change the status.

That line goes to `error_log()`. To have it in your own log, with the exception and trace, give the runtime the
app's logger: `new SapiRuntime(logger: $logger)`, or `new FrankenPhpWorkerRuntime(logger: $logger)`. It is then
logged as `critical`, and still goes to `error_log()` if the logger fails too.

## Worker mode

A worker script runs `bootstrap.php` once, then loops: FrankenPHP resets the superglobals for each request,
the runtime builds the request from them, calls the app and emits the response. The container, router and
route tables are built once and reused, which is why a request costs far less than a boot (numbers:
[benchmarks](/reference/benchmarks#a-whole-request)).

Two things to know:

- **`maxRequests`** is `0` (run until FrankenPHP stops the worker) or a positive number. After that many
  requests `run()` returns, the script ends and FrankenPHP starts it again, so a fresh boot releases
  whatever grew in memory. A negative value throws `InvalidArgumentException` when the runtime is built:
  `maxRequests must be 0 (no limit) or a positive number of requests, got <value>.`, where `<value>` is what you passed.
- **Run anywhere else**, such as php-fpm or the CLI, and `run()` throws a `LogicException`, because
  `frankenphp_handle_request()` does not exist there: `FrankenPhpWorkerRuntime must run in a script
  FrankenPHP loads as a worker … Use Plumber\Runtime\SapiRuntime for php-fpm, the built-in server or classic
  mode.`

<ArchifyDiagram name="worker-lifetime" title="Worker mode: what lives as long as the worker, what lives for one request" :height="420" />

Everything above the `run()` call happens once per worker, everything the app does for a request happens
per request. That split is where worker-mode bugs come from. This one reads a request value at boot:

```php
// bootstrap.php: runs once per worker.

// Wrong: the first request's host, for every request after it.
$host = $_SERVER['HTTP_HOST'];

// Right: ask the request, inside a handler or middleware.
$app->get('/whoami', static fn(ServerRequestInterface $request): array =>
    ['host' => $request->getUri()->getHost()]);
```

Environment variables are fine to read at boot: they do not change while the worker runs.

The same rule applies to services and middleware: anything you `set()`, and every `static` property, lives
as long as the worker. [Container: worker mode](/guide/container#worker-mode) shows how that goes wrong,
[Database](/database/production#long-lived-workers) covers connections and
[resetting their session state between requests](/database/production#resetting-between-requests), and the
[FrankenPHP worker runtime](/frankenphp/) page covers which script FrankenPHP runs as the worker.

## The emitter

`SapiEmitter` sends the response through PHP: headers with `header()`, then the status line, then the body
with `echo`. A body whose size is known and at most 1 MiB (every body `Responder` makes) goes out in one
write; any other body in chunks of 8 KiB. `new SapiEmitter(chunkSize: 65_536)` sets one chunk size for every
body; a size below 1 throws `InvalidArgumentException`.

It leaves message framing to the server, but tells it the body's length when it knows it:

- `Set-Cookie` is never folded: each value is its own header line.
- `Transfer-Encoding` is dropped.
- A response without `Content-Length` gets one when the emitter knows the length: the body ends within the first
  chunk, or it is seekable and of known size (every body `Responder` and `HttpFactory` create). Not when
  `zlib.output_compression` or an output handler other than PHP's plain buffer rewrites the output. Without it
  FrankenPHP streams any body over 2 KiB chunked, which costs a 100 KB response about a tenth of its throughput
  (see [the comparison](/reference/comparison)). A `Content-Length` the response already has is kept.
- A bodiless response (1xx, 204, 205, 304) gets no body and, except 304, no `Content-Length`.

If headers were already sent, `emit()` throws a `RuntimeException` naming the file and line that sent them,
which `LastResort` logs (above). It also throws, before sending any header, when the body is not readable
(write-only, closed or detached), so the handler's headers (a `Set-Cookie`) never go out with a failed response.

An emitter is anything that implements `EmitterInterface`, one method. An emitter that keeps the response
instead of sending it makes the whole runtime testable without a server. `SapiRuntime` reads the request
from the superglobals, so a test sets the ones it needs first:

```php
use Plumber\{Runtime\Contract\EmitterInterface, Runtime\SapiRuntime};
use Psr\Http\Message\ResponseInterface;

final class CapturingEmitter implements EmitterInterface
{
    public ?ResponseInterface $response = null;

    public function emit(ResponseInterface $response): void
    {
        $this->response = $response;
    }
}

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/health';

$emitter = new CapturingEmitter();
new SapiRuntime(emitter: $emitter)->run($app); // $app has GET /health

$emitter->response->getStatusCode(); // 200
```

## Your own runtime

A runtime implements `RuntimeInterface`: one method, `run(RequestHandlerInterface $handler): void`.
Core's building blocks are public, so a runtime for another server is a few lines over them:

| Piece | Does |
|---|---|
| `new ServerRequestCreator()->fromGlobals()` | builds the PSR-7 request from the superglobals, never throwing on client input |
| `SapiEmitter` | sends the response through the SAPI (`header()`, `echo`) |
| `LastResort::serve(Closure, ?LoggerInterface)` | runs one request; whatever escapes the app is logged (through the logger, else `error_log()`) and answered with a bare 500 |

```php
use Plumber\{Http\ServerRequestCreator, Runtime\Contract\RuntimeInterface, Runtime\LastResort, Runtime\SapiEmitter};
use Psr\Http\Server\RequestHandlerInterface as Handler;

final readonly class LoopRuntime implements RuntimeInterface
{
    public function run(Handler $handler): void
    {
        while (next_request()) { // your server's "wait for the next request" call
            LastResort::serve(function () use ($handler): void {
                new SapiEmitter()->emit($handler->handle(new ServerRequestCreator()->fromGlobals()));
            });
        }
    }
}
```

Wrap each request, not the loop: a guard around the loop would end it on the first failure.

`LastResort` answers through `header()` (it first drops the headers the failed request set), so it suits SAPI-based servers. A server that
hands you PSR-7 objects instead (no superglobals, no SAPI output) needs its own guard that sends a 500
through the server's API. [`FrankenPhpWorkerRuntime`](https://github.com/plumberphp/plumber/blob/main/packages/frankenphp/src/FrankenPhpWorkerRuntime.php)
is a complete example: a constructor check, one guarded closure and a loop. See [Packages](/guide/packages)
for publishing a runtime.

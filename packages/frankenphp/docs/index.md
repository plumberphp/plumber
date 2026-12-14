---
description: "plumberphp/frankenphp: run a Plumber app as a FrankenPHP worker. Boot once, serve many requests, maxRequests, and the state that must not outlive a request."
---

# FrankenPHP worker runtime

A **worker** is a PHP process that FrankenPHP starts once and keeps alive. It runs your boot script one time
(`bootstrap.php`: build the container and the routes, return the `App`), then handles request after request from
the same memory, which costs [far less](/reference/benchmarks#a-whole-request) than booting for every request. In
**classic mode** (php-fpm, the built-in server) every request boots the app again. `FrankenPhpWorkerRuntime` is
the loop that runs inside a worker.

```sh
composer require plumberphp/frankenphp
```

## Set it up

Two files: the worker script, and the Caddy config that tells FrankenPHP to run it.

```php [worker.php]
use Plumber\FrankenPhp\FrankenPhpWorkerRuntime;

$app = require __DIR__ . '/bootstrap.php';

new FrankenPhpWorkerRuntime(maxRequests: 10_000)->run($app);
```

```caddyfile
# inside php_server {}
worker {
    file /var/www/html/worker.php
    match *
}
```

`match *` sends every request that is not a static file to the worker. Which script is the worker is set here,
in Caddy, not detected by the app: the production image does it in `docker/caddy/worker.caddyfile`, see
[Docker](/guide/docker#production) and the [Fly.io example](/guide/deployment). The same `bootstrap.php` also
serves classic mode through `SapiRuntime`, see [runtimes](/guide/runtimes).

`FrankenPhpWorkerRuntime` takes four constructor arguments, all optional: `maxRequests` (below), `requests:` and
`emitter:`, which replace core's `ServerRequestCreator` and `SapiEmitter`, and `logger:`, a PSR-3 logger that receives
the `critical` record of a failure outside the app (default: `error_log()`).

## What one request does

1. FrankenPHP resets the superglobals (`$_SERVER`, `$_GET`, ...) for the request.
2. The runtime builds a PSR-7 request from them and passes it to the app.
3. The runtime sends the response.
4. It runs `gc_collect_cycles()`, so reference cycles do not pile up between requests.

Then it waits for the next request. The loop ends when FrankenPHP stops the worker or `maxRequests` is
reached; `run()` returns and the worker script ends.

## When a request fails

| What fails | The client gets | The worker |
|---|---|---|
| A handler or middleware throws | `500 {"error":"Internal Server Error"}` from the app's `ErrorMiddleware`; the exception is logged | keeps serving |
| Something outside the app's own error handling: the pipeline can't be built, or sending the response fails | a bare `500` from core's `LastResort` (unless the headers are already sent); one `[plumber] …` line goes to `error_log`, or a `critical` record to the logger passed as `new FrankenPhpWorkerRuntime(logger: $logger)` | keeps serving |

Both count toward `maxRequests`. A broken binding is the usual `LastResort` case, and it fails every request
the same way until you fix it and restart:

```php
$container->set(LoggerInterface::class, static fn() => throw new LogicException('LOG_FILE is not set'));
```

```text
[plumber] LogicException: LOG_FILE is not set in /app/bootstrap.php:8
```

The app answers its own failures as JSON (404, 401, validation errors): see [handlers](/guide/handlers).

## Running it in the wrong place

`run()` calls `frankenphp_handle_request()`, which only exists inside a FrankenPHP worker. Anywhere else
(php-fpm, the built-in server, the CLI) it throws before serving anything:

```text
LogicException: FrankenPhpWorkerRuntime must run in a script FrankenPHP loads as a worker:
frankenphp_handle_request() is not available here. Use Plumber\Runtime\SapiRuntime for php-fpm,
the built-in server or classic mode.
```

## maxRequests

`maxRequests` is `0` (the default: the worker runs until FrankenPHP stops it) or a positive number. A negative
one throws `InvalidArgumentException` when the runtime is built.

A finite value is a safety net against slow leaks. After that many requests `run()` returns, the worker script
ends and FrankenPHP starts it again, so the fresh boot releases whatever grew in memory (statics, caches, a
leaking extension). The price is one boot per restart. These docs use `10_000`; lower it if worker memory
climbs between restarts, and fix the leak rather than relying on the restart.

## Worker mode pitfalls

Everything built in `bootstrap.php` lives as long as the worker: the container and its `set()` services, the
router, middleware instances. Request data must never be stored in them. Nothing throws when you do; the
bug shows up as one client seeing another's data.

### State on a shared object

Here the middleware saves the user in a shared service. A request without an `x-user` header keeps the
previous request's user:

```php [bootstrap.php: wrong]
use Plumber\{App, Container\Container};
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\{MiddlewareInterface, RequestHandlerInterface};

final class CurrentUser
{
    public ?string $name = null;
}

final class Identify implements MiddlewareInterface
{
    public function __construct(private CurrentUser $user) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface
    {
        if ($request->hasHeader('x-user')) {
            $this->user->name = $request->getHeaderLine('x-user');
        }

        return $next->handle($request);
    }
}

$container = new Container();
$container->set(CurrentUser::class, static fn() => new CurrentUser());

$app = new App($container);
$app->middleware(Identify::class);
$app->get('/me', static fn(CurrentUser $user): array => ['user' => $user->name]);

return $app;
```

```text
GET /me  x-user: alice   200 {"user":"alice"}
GET /me                  200 {"user":"alice"}   <- alice again
```

Put per-request state on the request, where it dies with the request:

```php [bootstrap.php: right]
final readonly class Identify implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface
    {
        $name = $request->getHeaderLine('x-user');

        return $next->handle($request->withAttribute('user', $name === '' ? null : $name));
    }
}

$app = new App();
$app->middleware(Identify::class);
$app->get('/me', static fn(ServerRequestInterface $request): array => ['user' => $request->getAttribute('user')]);

return $app;
```

```text
GET /me  x-user: alice   200 {"user":"alice"}
GET /me                  200 {"user":null}
```

Declare services and middleware `final readonly` where you can. Then the mistake above throws an `Error` the first
time it runs (`CurrentUser` could not have a writable `$name`) instead of leaking.

### Reading the request at boot

`bootstrap.php` runs once, before any request, and a `set()` factory runs on its first `get()`, usually inside
the first request. Neither may read `$_SERVER`, `$_GET` or a cookie: every later request would see that one
value. Read them from the request, in a handler or middleware. Environment variables are fine: they do not
change while the worker runs. The [runtimes guide](/guide/runtimes#worker-mode) has an example.

### Statics and caches that only grow

A static array lives as long as the worker. Keyed by a value the client chooses, it grows with every new value
until the worker restarts. Key it by something the code controls, such as an enum, and its size has a maximum:

```php
enum Currency: string
{
    case Eur = 'EUR';
    case Usd = 'USD';
}

final class Rates
{
    /** @var array<string, float> */
    private static array $cache = [];

    // Wrong: a client can send "AAA", "AAB", ... and every one adds an entry.
    public static function byCode(string $code): float
    {
        return self::$cache[$code] ??= fetchRate($code);
    }

    // Right: at most two entries.
    public static function rate(Currency $currency): float
    {
        return self::$cache[$currency->value] ??= fetchRate($currency->value);
    }
}
```

A route parameter typed `Currency` is turned into one for you, and a value that is not a case is a 404 (see
[handlers](/guide/handlers#arguments)). Convert a query-string or body value with `Currency::tryFrom()` yourself.

### Code changes need a restart

The worker loaded your code when it booted, so an edit is not seen until the worker restarts. In development,
run in classic mode, or add the `watch` option to the Caddy `worker` block so FrankenPHP restarts the worker
when files change.

### Connections

A database connection lives across requests too, and so does whatever a request leaves on it (temporary tables,
`SET`s). `plumberphp/database` drops a connection it knows is lost and reconnects on a later query: see
[long-lived workers](/database/production#long-lived-workers). `Database::reset()` clears most of that state
between requests (what it leaves is in the
[per-driver table](/database/production#resetting-between-requests)): call it from an outermost middleware.

## Test for leaks without FrankenPHP

A worker is one `$app` handling many requests, so a test can do the same: boot once, send the request that sets
state first, then one that must not see it. This catches the first pitfall:

```php
use Plumber\Http\Factory\HttpFactory;

it('keeps no user between requests', function (): void {
    $app = require __DIR__ . '/../bootstrap.php'; // once, like a worker boot
    $factory = new HttpFactory();

    $app->handle($factory->createServerRequest('GET', '/me')->withHeader('x-user', 'alice'));
    $second = $app->handle($factory->createServerRequest('GET', '/me'));

    expect((string) $second->getBody())->toBe('{"user":null}');
});
```

With the wrong `Identify` the second body is `{"user":"alice"}` and the test fails.

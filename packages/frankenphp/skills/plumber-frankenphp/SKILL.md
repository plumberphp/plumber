---
name: plumber-frankenphp
description: Runs Plumber PHP apps as FrankenPHP workers with plumberphp/frankenphp (boot once, serve many). Use when writing worker.php or the Caddy worker config, choosing maxRequests, or reviewing whether services, middleware, statics and caches are safe across requests in worker mode.
metadata:
  author: Nandor Dudas
  version: '2026.12.09'
---

# plumber-frankenphp

Classic PHP (php-fpm, the built-in server) runs `bootstrap.php` for every request and forgets everything
afterwards. A **FrankenPHP worker** runs it once, then serves many requests from the same process. That is
faster, and it changes one rule: **an object built at boot lives until the worker restarts, so it must not
remember a request.**

`composer require plumberphp/frankenphp`. Namespace `Plumber\FrankenPhp`. Guide: https://plumberphp.dev/frankenphp/

## Set it up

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

`match *` sends every request that is not a static file to the worker. `public/index.php` stays as it is, for
classic mode: it runs `Plumber\Runtime\SapiRuntime`. The same `bootstrap.php` serves both.

`run()` outside a FrankenPHP worker (php-fpm, the built-in server, the CLI) throws a `LogicException`: it calls
`frankenphp_handle_request()`, which only exists there. Use `SapiRuntime` in those places and in classic
FrankenPHP.

## maxRequests

- `0` (the default) never recycles the worker: it runs until FrankenPHP stops it.
- A positive value is a safety net against slow leaks: after that many requests the worker script ends and
  FrankenPHP starts a fresh one (one more `bootstrap.php` run), releasing whatever grew. Lower it if worker
  memory climbs between restarts.
- A negative value throws `InvalidArgumentException`. The restart does not replace fixing the leak.

## When a request fails

A handler or middleware that throws is answered by the app with `500 {"error":"Internal Server Error"}`. A
failure the app cannot answer itself (a container that cannot build the pipeline, an emitter that cannot send)
is logged as `[plumber] …` and answered with a bare 500 unless the headers are already sent. The worker keeps
serving either way. Pass `new FrankenPhpWorkerRuntime(logger: $logger)` to receive the `critical` record
of such a failure on a PSR-3 logger instead of `error_log()`.

## What lives how long

| Built with | Lifetime in a worker |
| --- | --- |
| `$container->set()`, `instance()`, a middleware **instance**, the router, `static` properties | the worker |
| `factory()`, or autowiring (a class nobody bound) | one `get()` |
| a middleware or handler registered **by class name** | one request when autowired; the worker when you `set()` it |
| the `ServerRequestInterface` and anything on it (`withAttribute()`) | one request |

Rule: long-lived objects hold **configuration and collaborators**. Request data goes on the request.

## Pitfall 1: request state in a shared service

```php
// bootstrap.php
final class CurrentUser
{
    public ?string $name = null;
}

$container->set(CurrentUser::class, static fn(): CurrentUser => new CurrentUser()); // one object, all requests
$app->middleware(Authenticate::class);
$app->get('/me', static fn(CurrentUser $current): array => ['user' => $current->name]);

// Wrong: the middleware writes into the shared object.
final readonly class Authenticate implements MiddlewareInterface
{
    public function __construct(private CurrentUser $current) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($request->hasHeader('x-user')) {
            $this->current->name = $request->getHeaderLine('x-user');
        }

        return $handler->handle($request);
    }
}
```

Run it: a request with `x-user: ada` answers `{"user":"ada"}`, and the next request with **no** header also
answers `{"user":"ada"}`: it inherits the previous user. The bug does not show in a classic-mode test. The fix is
to stop binding `CurrentUser`, and to let the request carry the user:

```php
// Right: the request carries it; nothing long-lived changes.
public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
{
    $name = $request->getHeaderLine('x-user') ?: null;

    return $handler->handle($request->withAttribute('user', $name));
}

// in the handler
static fn(ServerRequestInterface $request): array => ['user' => $request->getAttribute('user')];
```

## Pitfall 2: a middleware that counts

```php
final class Tally implements MiddlewareInterface
{
    private int $seen = 0; // survives requests only if this object does

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $handler->handle($request->withAttribute('seen', ++$this->seen));
    }
}
```

`$app->middleware(Tally::class)` autowires it per request: two requests see `seen` as `1` and `1`.
`$app->middleware(new Tally())`, or `$container->set(Tally::class, …)` plus the class name, makes one object serve
every request: `1` and `2`. A `readonly` class cannot hold a counter at all, so PHP rejects this mistake when
you write it. It cannot stop a write into a shared service, as in Pitfall 1: `Authenticate` above is `readonly`.

## Pitfall 3: a cache that never stops growing

```php
final class PageCache // bound with set(): lives as long as the worker
{
    /** @var array<string, string> */
    private array $pages = [];

    public function page(string $path): string
    {
        // Wrong: one entry per distinct path any client sends.
        return $this->pages[$path] ??= $this->render($path);
    }
}
```

Key a cache by values from code (an enum, a fixed list of pages), or cap its size. `static` properties follow
the same rule: they last as long as the worker.

## Pitfall 4: reading the request at boot

```php
// bootstrap.php runs once per worker.
$host = $_SERVER['HTTP_HOST'];                               // Wrong: read once, at boot, never updated.
$app->get('/whoami', static fn(ServerRequestInterface $r): array => ['host' => $r->getUri()->getHost()]); // Right
```

A `set()` factory runs on its first `get()`, which is inside the first request, so it counts as boot code
too: `static fn(): Locale => new Locale($_SERVER['HTTP_ACCEPT_LANGUAGE'])` freezes the first client's language
for every later request. Read it from the request in the handler, or pass the request into a method.

Environment variables are fine to read at boot: they do not change while the worker runs.

## Check for leaks without FrankenPHP

A worker is one `$app` handling many requests, so a test can do the same: boot once, send two requests, and
compare. Send the request that sets state first, then one that must not see it:

```php
use Plumber\Http\Factory\HttpFactory;

it('keeps no user between requests', function (): void {
    $app = require __DIR__ . '/../bootstrap.php'; // once, like a worker boot
    $factory = new HttpFactory();

    $app->handle($factory->createServerRequest('GET', '/me')->withHeader('x-user', 'ada'));
    $second = $app->handle($factory->createServerRequest('GET', '/me'));

    expect((string) $second->getBody())->toBe('{"user":null}');
});
```

With Pitfall 1's bug the second body is `{"user":"ada"}` and the test fails.

## Database connections

A connection in a `set()` service persists. `plumberphp/database` drops one it knows is lost and reconnects on
the next query (see the `plumber-database` skill); keep server idle timeouts above the worker's quietest stretch. Session state (`SET`, advisory locks, a raw
`BEGIN`) outlives the request too: `$db->reset()` clears most of it, called per request from an outermost
middleware (`try { return $handler->handle($request); } finally { $db->reset(); }`); the `plumber-database` skill
lists what it leaves.

## Review checklist

- [ ] No `$_SERVER`, `$_GET` or `$_COOKIE` read in `bootstrap.php` or in a constructor of a `set()` service.
- [ ] No property of a `set()` service, middleware instance or static is written while handling a request,
      except a bounded cache.
- [ ] Per-request data travels as a request attribute or a return value.
- [ ] Classes with no reason to change after construction are `readonly`.
- [ ] `maxRequests` is a finite number in production.

Guide: https://plumberphp.dev/frankenphp/

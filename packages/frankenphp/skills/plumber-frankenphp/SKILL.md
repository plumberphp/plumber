---
name: plumber-frankenphp
description: Runs Plumber PHP apps as FrankenPHP workers with plumberphp/frankenphp (boot once, serve many). Use when writing worker.php or the Caddy worker config, choosing maxRequests, or reviewing whether services, middleware, statics and caches are safe across requests in worker mode.
metadata:
  author: Nandor Dudas
  version: '2026.12.19'
---

# plumber-frankenphp

Classic mode runs `bootstrap.php` for every request and forgets everything afterwards. A FrankenPHP worker runs it
once and serves many requests from the same process, so **an object built at boot lives until the worker restarts
and must not remember a request.**

`composer require plumberphp/frankenphp`. Namespace `Plumber\FrankenPhp`. Guide: https://plumberphp.dev/frankenphp/

## Set it up

```php
// worker.php
use Plumber\App;
use Plumber\FrankenPhp\FrankenPhpWorkerRuntime;

/** @var App $app */
$app = require __DIR__ . '/bootstrap.php';

$app->run(new FrankenPhpWorkerRuntime(maxRequests: 10_000)); // restart every 10k requests; 0 = never
```

```caddyfile
# inside php_server {}
worker {
    file /var/www/html/worker.php
    match *
}
```

`match *` sends every request that is not a static file to the worker. `public/index.php` stays for classic mode
(`SapiRuntime`); the same `bootstrap.php` serves both. `run()` outside a FrankenPHP worker (php-fpm, the CLI)
throws `LogicException`: it calls `frankenphp_handle_request()`.

`maxRequests`: `0` (default) runs until FrankenPHP stops the worker; a positive value restarts it after that many
requests (a safety net against slow leaks, not a fix: use a finite number in production); a negative one throws
`InvalidArgumentException`.

A handler or middleware that throws is answered by the app with a 500. A failure the app cannot answer (the
pipeline can't be built, the emitter fails) goes to the app's logger as `critical` and is answered with a bare 500;
the worker keeps serving.

## What lives how long

| Built with | Lifetime in a worker |
| --- | --- |
| `$container->set()`, `instance()`, a middleware instance, the router, `static` properties | the worker |
| `factory()`, or autowiring (a class nobody bound) | one `get()` |
| a middleware or handler registered by class name | one request when autowired; the worker when you `set()` it |
| the `ServerRequestInterface` and anything on it (`withAttribute()`) | one request |

Long-lived objects hold configuration and collaborators. Request data goes on the request.

## Pitfall 1: request state in a shared service

```php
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

A request with `x-user: ada` answers `{"user":"ada"}`, and the next one with no header answers it too (a classic-mode
test never shows it). Stop binding `CurrentUser`; let the request carry the user:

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

`$app->middleware(Tally::class)` autowires it per request: `seen` is `1` and `1`. `$app->middleware(new Tally())`, or
`$container->set(Tally::class, …)` plus the class name, makes one object serve every request: `1` and `2`. A
`readonly` class can't hold a counter, but that doesn't stop a write into a shared service (Pitfall 1).

## Pitfall 3: a cache that never stops growing

A `set()` service holding `private array $pages` filled by `$this->pages[$path] ??= $this->render($path)` grows by
one entry per path any client sends. Key a cache by values from code (an enum, a fixed list), or cap its size. `static` properties last as long as the
worker too.

## Pitfall 4: reading the request at boot

`$host = $_SERVER['HTTP_HOST'];` in `bootstrap.php` is read once and never updated. Read it from the request in the
handler (`$request->getUri()->getHost()`). A `set()` factory runs on its first `get()`, inside the first request, so
it counts as boot code: `new Locale($_SERVER['HTTP_ACCEPT_LANGUAGE'])` freezes the first client's language.
Environment variables are fine at boot.

## Check for leaks without FrankenPHP

A worker is one `$app` handling many requests: boot once, send the request that sets state, then one that must not
see it.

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

## Connections

A `set()` connection persists; session state (`SET`, advisory locks, a raw `BEGIN`) outlives the request, so call
`$db->reset()` per request from an outermost middleware (`plumber-database` skill). The shared Redis client keeps an
open `MULTI`, a `WATCH` or a `SELECT` the same way: register `$app->outerMiddleware(ResetConnection::class)`
before any other outer middleware (`plumber-redis` skill), and use `$client->transaction(fn)`, never a bare
`multi()` or `select()`.

## Slow clients

A worker thread takes a request once its headers arrive, and PHP reads a POST body before the app runs, so a client
that sends its body slowly holds the thread until the last byte, whatever the route answers. FrankenPHP starts two
worker threads per CPU: that many slow uploads stall every other request. An internet-facing worker pool needs a
proxy in front that buffers whole requests (nginx by default, Caddy `reverse_proxy` with `request_buffers`): then no
slow upload reaches a worker. Behind it, or until there is one:

```caddyfile
# a site-level Caddy file (serversideup/php: /etc/frankenphp/caddyfile-server.d/): 413 before PHP reads the body
request_body {
    max_size 1MB
}
```

- keep PHP's `post_max_size` and `upload_max_filesize` at or above it, so Caddy refuses first: Caddy reads `1MB` and
  `1M` as 1,000,000 bytes, PHP reads `1M` as 1,048,576. In serversideup/php, `max_size {$PHP_POST_MAX_SIZE}` uses
  one setting for both;
- give FrankenPHP thread headroom: a `max_threads` in the global `frankenphp` block (serversideup/php:
  `FRANKENPHP_CONFIG`) above the 2 threads per CPU it starts, or it won't start. Size it to memory: about 2 MB per
  thread plus the body it holds. The example images start with 64, or 2 per CPU plus one on 32 CPUs or more;
- no timeout instead: Caddy's `read_body` also ends a request with a body that is still running at that age.

## Review checklist

- No `$_SERVER`, `$_GET` or `$_COOKIE` read in `bootstrap.php` or in a `set()` factory.
- No property of a `set()` service, middleware instance or static is written while handling a request, except a
  bounded cache. Per-request data travels as a request attribute or a return value.
- Classes with no reason to change after construction are `readonly`. `maxRequests` is finite in production.
- Internet-facing: a buffering proxy sits in front. Without one, bodies are bounded before PHP reads them and
  `max_threads` leaves headroom above the boot threads.

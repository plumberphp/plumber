---
description: "The rules for code that boots once and serves many requests, how to test for leaks, and how to choose between the classic runtime and a FrankenPHP worker."
---

# Worker mode

In **classic mode** (php-fpm, `php -S`) every request boots the app from scratch and the process ends. In
**worker mode** a FrankenPHP worker boots the app once and serves many requests from the same process, so a
request costs far less than a boot (numbers: [benchmarks](/reference/benchmarks#a-whole-request)). The price is
one rule: **nothing built once may hold per-request state.**

Everything `bootstrap.php` builds lives as long as the worker: the container and its `set()` services, the
router, middleware instances, every `static` property. Nothing throws when you break the rule: one client sees
another's data, and only in production, because classic mode forgets everything.

<ArchifyDiagram name="worker-lifetime" title="Worker mode: what lives as long as the worker, what lives for one request" :height="420" />

## State on a shared object

This middleware stores the caller in a shared service, and only when a header is present:

```php
$container->set(CurrentUser::class, static fn(): CurrentUser => new CurrentUser());

$app->middleware(static function (Request $request, Handler $next) use ($container) {
    $name = $request->getHeaderLine('X-User');
    if ($name !== '') {
        $container->get(CurrentUser::class)->name = $name; // never cleared
    }

    return $next->handle($request);
});
$app->get('/me', static fn(CurrentUser $user): array => ['user' => $user->name]);
// GET /me with X-User: ann → {"user":"ann"}
// GET /me with no header    → {"user":"ann"}   an anonymous request, answered as ann
```

Put per-request data on the request instead, where it dies with the request:

```php
$app->middleware(static function (Request $request, Handler $next) {
    $name = $request->getHeaderLine('X-User');

    return $next->handle($request->withAttribute('user', $name === '' ? null : $name));
});
$app->get('/me', static fn(Request $request): array => ['user' => $request->getAttribute('user')]);
// GET /me with no header → {"user":null}
```

Declare services and middleware `final readonly` where you can: the mistake then throws instead of leaking. A
middleware class listed by name is autowired per request; binding it with `set()` makes one instance serve all.

## Other places state hides

- **The request at boot.** `bootstrap.php` and a `set()` factory's first run happen once. Neither may read
  `$_SERVER`, `$_GET` or a cookie: ask the request in a handler. Environment variables are fine.
- **Statics and caches that only grow.** A static array keyed by a value the client chooses grows until the
  worker restarts. Key it by something your code controls, such as an enum case.
- **Connections.** A database connection outlives the request, and so does what a request leaves on it (an open
  transaction, `SET`s, temporary tables). [`reset()`](/database/#workers-and-production) between requests rolls
  back the transaction; `disconnect()` gives a fresh session. On Redis an open `MULTI`, a `WATCH` or a `SELECT`
  reaches the next request: register [`ResetConnection`](/redis/#worker-mode) with `outerMiddleware()`.
- **Code changes.** An edit needs a restart. In development run classic mode, or add `watch` to the Caddy block.

## Test for leaks

A worker is one `$app` handling many requests, so a test can boot once, send the request that sets state, then
one that must not see it. With the shared service above the second body is `{"user":"ann"}`, and this fails:

```php
$app = require __DIR__ . '/../bootstrap.php'; // once, like a worker boot
$factory = new HttpFactory();

$app->handle($factory->createServerRequest('GET', '/me')->withHeader('X-User', 'ann'));
$second = $app->handle($factory->createServerRequest('GET', '/me'));

expect((string) $second->getBody())->toBe('{"user":null}');
```

## Choosing a runtime

A **runtime** builds each request from the PHP superglobals, calls the app and sends the response. The entry script
picks it, so `bootstrap.php` returns the app and each runtime gets a small entry script:

| Runtime | Package | Serves | Boots |
|---|---|---|---|
| `SapiRuntime` | core | php-fpm, mod_php, `php -S`, FrankenPHP without a worker | every request |
| `FrankenPhpWorkerRuntime` | [`plumberphp/frankenphp`](/frankenphp/) | a FrankenPHP worker script | once per worker |

<ArchifyDiagram name="runtimes" title="Classic vs worker runtime" :height="320" />

Develop in classic mode, where an edit shows on the next request; stay there on a host with only php-fpm. Move
production to a worker once the leak test above passes. `$app->run()` uses `SapiRuntime`; the starter's worker
script passes the other one:

<<< @/examples/starter/worker.php

After `maxRequests` requests `run()` returns and FrankenPHP boots the script again: a safety net against slow
leaks, not a fix for one ([maxRequests](/frankenphp/#maxrequests)). Outside a worker, `run()` throws a
`LogicException` that points you to `SapiRuntime`. A failure around the app (a pipeline that can't be built, a
failed emitter) is caught by `LastResort`: one log line, a bare 500, and the worker lives on.

Another server: [Writing a runtime](/guide/architecture#writing-a-runtime). The worker image:
[Deployment](/guide/deployment).

## Slow clients {#slow-clients}

A worker thread takes a request as soon as its headers arrive, and PHP reads a POST body before the app runs. A
client that sends its body slowly holds the thread until the last byte, whatever the route answers. FrankenPHP starts
two worker threads per CPU, so as many slow uploads hold them all and every other request waits.

An internet-facing worker pool needs a proxy in front that buffers each request whole before passing it on: nginx does
by default, Caddy's `reverse_proxy` with `request_buffers`. Then no slow upload reaches a worker. Behind it, or until
there is one:

- bound bodies before PHP reads them, so a large upload is refused, not read;
- leave thread headroom: a `max_threads` above the threads started at boot (FrankenPHP won't start with less), so
  FrankenPHP adds threads instead of queueing. That raises the bar, it doesn't remove it.

A timeout is no substitute: Caddy's `read_body` also ends a request with a body that is still running at that age,
response included. The example images bound bodies and leave headroom; [Deployment](/guide/deployment#the-image) says
how to raise either.

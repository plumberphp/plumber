---
title: Your worker remembers
description: "A FrankenPHP worker boots once and serves many requests, so a static, a shared service or a growing array outlives its request. How to find and stop each."
publishedAt: 2027-01-06
tags: [frankenphp, worker-mode]
coverAlt: "Water flows along a pipe into a U-shaped trap and out the other side. The bend of the trap holds a pool of copper-coloured water that stays behind, under a gauge."
references:
  - title: "FrankenPHP: Worker mode, State persistence"
    url: https://frankenphp.dev/docs/worker/#state-persistence
    kind: docs
    note: "What a FrankenPHP worker keeps between requests, in the runtime's own words."
  - title: "FrankenPHP: Worker mode, Superglobals behavior"
    url: https://frankenphp.dev/docs/worker/#superglobals-behavior
    kind: docs
    note: "Which globals are reset for each request, and why your objects and statics are not."
  - title: "PHP manual: Using static variables"
    url: https://www.php.net/manual/en/language.variables.scope.php#language.variables.scope.static
    kind: docs
    note: "A static keeps its value between calls, for the whole life of the process."
  - title: "PHP manual: Garbage Collection"
    url: https://www.php.net/manual/en/features.gc.php
    kind: docs
    note: "Reference counting and cycle collection, and why memory that is still referenced is never freed."
  - title: "PHP manual: memory_get_usage()"
    url: https://www.php.net/manual/en/function.memory-get-usage.php
    kind: docs
    note: "The number the post's memory test watches across requests."
  - title: "Laravel Octane: Dependency injection and Octane"
    url: https://laravel.com/docs/octane#dependency-injection-and-octane
    kind: docs
    note: "The same trap in another framework's long-running workers: a container singleton holding a request."
  - title: "Plumber PHP guide: Worker mode"
    url: https://plumberphp.dev/guide/worker-mode
    kind: docs
    note: "What lives how long in a Plumber app, the two-request leak test, and choosing a runtime."
  - title: "plumberphp/frankenphp: maxRequests"
    url: https://plumberphp.dev/frankenphp/#maxrequests
    kind: docs
    note: "The worker script's restart limit, and what it can and can't protect you from."
---

<llm-only>

# Your worker remembers

</llm-only>

Under php-fpm every request starts from nothing, so code that remembers things gets away with it: the memory is gone
before the next request arrives. A FrankenPHP worker boots your app once and serves thousands of requests from the
same memory. Whatever one request leaves behind, the next one finds, and nothing throws.

## One boot, many requests

In worker mode `bootstrap.php` runs once. The container and everything its `set()` factories build, the router, a
middleware instance and every `static` property live as long as the worker. Only the request, and what travels on it,
dies at the end of each round. A shared object that holds configuration is fine. One that holds a request leaks it.

There are three ways it happens: a static, a shared service and an array that only grows.

Press play for a guided walk through what is built once and what is built for every request:

<ArchifyDiagram name="blog/your-worker-remembers/worker-lifetime.story" title="Built once at boot, built again for every request" :height="520" />

## A static that cached the first request

This was a sound memo under php-fpm, where statics reset for every request:

```php
final class Language
{
    private static ?string $current = null;

    public static function of(Request $request): string
    {
        return self::$current ??= substr($request->getHeaderLine('Accept-Language'), 0, 2) ?: 'en';
    }
}

$app->get('/', static fn(Request $request): array => ['language' => Language::of($request)]);
// GET / with Accept-Language: de-DE → {"language":"de"}
// GET / with Accept-Language: fr-FR → {"language":"de"}
```

In a worker the first visitor's language becomes everyone's, until the worker restarts. Boot code freezes the same
way: a `set()` factory runs once, on its first `get()`, so a factory that reads `$_SERVER` or a header keeps the first
client's value. Read the request in the handler, and drop the static: parsing one header costs less than the bug.

## A service that keeps the last user

This middleware writes the caller into a shared service, and only when a header is present (the sample from
[Worker mode](/guide/worker-mode), run by core's test suite):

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

<BlogImage id="your-worker-remembers/last-user" alt="Two requests pass through one worker. The first, with X-User: ann, writes ann into the shared CurrentUser box. The second, with no header, reads ann from the same box and is answered as ann." caption="The service outlives both requests. The second reads what the first wrote." />

Swap the header for a session cookie and an anonymous visitor sees someone's account page. Classic mode never shows
it, because classic mode builds a new `CurrentUser` for every request. Put the caller on the request instead, where it
dies with the request:

```php
$app->middleware(static function (Request $request, Handler $next) {
    $name = $request->getHeaderLine('X-User');

    return $next->handle($request->withAttribute('user', $name === '' ? null : $name));
});
$app->get('/me', static fn(Request $request): array => ['user' => $request->getAttribute('user')]);
// GET /me with no header → {"user":null}
```

Then make the mistake loud. A `final readonly` class can't be written after its constructor, so the next person who
tries gets an `Error` in their first test instead of a leak in production:

```php
final readonly class CurrentUser
{
    public function __construct(public ?string $name = null) {}
}
// $user->name = 'ann' → Error: Cannot modify readonly property CurrentUser::$name
```

The same goes for middleware. One registered by class name is autowired for each request; one passed as an instance,
or bound with `set()`, serves them all with one object.

## An array that only grows

This one leaks memory, not data. A cache in a shared service, keyed by whatever the client sends:

```php
final class PageCache
{
    /** @var array<string, string> */
    private array $pages = [];

    public function get(string $slug): string
    {
        return $this->pages[$slug] ??= $this->render($slug); // render(): your template
    }
}

$container->set(PageCache::class, static fn(): PageCache => new PageCache());
$app->get('/pages/{slug}', static fn(string $slug, PageCache $pages): array => ['html' => $pages->get($slug)]);
```

Every slug a client invents adds an entry, and a scanner invents thousands. The worker runtime calls
`gc_collect_cycles()` after each request, and it changes nothing here: the collector frees what nothing references,
and the worker references this array until it stops.

Key a cache by values your code controls. A backed enum on the route parameter does it for you: core answers 404 for a
value that isn't a case, before your handler runs.

```php
enum Page: string
{
    case About = 'about';
    case Pricing = 'pricing';
}

// PageCache::get(Page $page) keys by $page->value: two entries, ever.
$app->get('/pages/{page}', static fn(Page $page, PageCache $pages): array => ['html' => $pages->get($page)]);
// GET /pages/p4711 → 404, and the cache never sees it
```

When the keys can't be a fixed list, cap the cache's size. Core holds itself to the same rule: the container caches
only names of classes that exist, so a made-up service id can't grow its map, and the plans it keeps for handlers are
keyed by the route table, never by a request.

## Find them before production

Each leak above passes a classic-mode test, because each test boots a fresh app. A worker is one `$app` handling many
requests, so the test that finds a leak boots once and sends two:

```php
$app = require __DIR__ . '/../bootstrap.php'; // once, like a worker boot
$factory = new HttpFactory();

$app->handle($factory->createServerRequest('GET', '/me')->withHeader('X-User', 'ann'));
$second = $app->handle($factory->createServerRequest('GET', '/me'));

expect((string) $second->getBody())->toBe('{"user":null}');
```

With the shared `CurrentUser` the second body is `{"user":"ann"}` and the test fails; with the request attribute it
passes. Swap the header for `Accept-Language` and it catches the static. For the growing array, send many requests
the app has never seen and measure:

```php
it('keeps memory flat over 10,000 paths it has never seen', function (): void {
    $app = require __DIR__ . '/../bootstrap.php';
    $factory = new HttpFactory();
    $send = static fn(int $i) => $app->handle($factory->createServerRequest('GET', "/pages/p{$i}"));

    $send(0);
    $before = memory_get_usage();
    foreach (range(1, 10_000) as $i) {
        $send($i);
    }

    expect(memory_get_usage() - $before)->toBeLessThan(1_000_000);
});
```

The `PageCache` keyed by slug fails it; the enum version stays under the bound. The first request is outside the
measurement on purpose: it builds the pipeline and the container's lazy services, which are meant to stay.

## The rules

- Request data travels on the request (`withAttribute()`) or as a return value, never on a property of something
  built at boot.
- Services and middleware are `final readonly` where they can be, so a write throws instead of leaking.
- Boot code and `set()` factories read the environment, never `$_SERVER`, `$_GET` or a cookie.
- A cache is keyed by values the code controls, or has a size limit.
- Connections are reset between requests: an open transaction or a Redis `MULTI` outlives the request too.
  [`reset()`](/database/#workers-and-production) for the database, [`ResetConnection`](/redis/#worker-mode) for
  Redis.

## maxRequests is a net, not a fix

Every worker script in the examples restarts after 10,000 requests, and a test holds them to it:

<<< @/examples/starter/worker.php

After `maxRequests` requests `run()` returns, FrankenPHP boots the script again and the fresh process releases
whatever grew. That caps the array, so memory climbs in a sawtooth instead of until the process runs out.

<BlogImage id="your-worker-remembers/memory" alt="A chart of worker memory against requests. An unbounded cache climbs steadily and drops back at each maxRequests restart, a sawtooth. A cache keyed by an enum stays flat." caption="A restart caps an unbounded cache. Only a bounded cache stays flat." />

It does nothing for the first two leaks. The anonymous visitor who sees ann's page is request two, not request
10,000: a restart only shortens how long the wrong answer lasts. Keep `maxRequests` finite in production, and fix the
leak the day you find one.

## Where to go next

- [Worker mode](/guide/worker-mode): what lives how long, the leak test, and choosing a runtime.
- [plumberphp/frankenphp](/frankenphp/): the worker script, the Caddy config and [maxRequests](/frankenphp/#maxrequests).
- The source: [`FrankenPhpWorkerRuntime`](https://github.com/plumberphp/plumber/blob/main/packages/frankenphp/src/FrankenPhpWorkerRuntime.php)
  and the [worker script test](https://github.com/plumberphp/plumber/blob/main/examples/app/tests/Unit/WorkerTest.php).

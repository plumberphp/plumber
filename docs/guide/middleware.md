---
description: "PSR-15 middleware globally, per group or per route: order of execution, writing one, errors, worker-mode safety, JsonBodyParser."
---

# Middleware

Middleware is code that runs around a [handler](/guide/handlers). It receives the request and a `$handler`
for the rest of the pipeline. It can change the request, call `$handler->handle($request)` to continue, change
the response on the way back, or return a response of its own and stop the request there. It is plain PSR-15:
any `Psr\Http\Server\MiddlewareInterface` works.

## Adding middleware

Add it globally, to a group, or to one route, as an instance, a closure, or a class name:

```php
$app->middleware(RequestId::class, JsonBodyParser::class);            // global, outermost first

$app->group('/admin', $routes, middleware: [RequireApiKey::class]);   // a group

$app->get('/report', $handler)->middleware(                           // one route
    static fn(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface
        => $next->handle($request)->withHeader('cache-control', 'no-store'),
);
```

A class name is resolved from the container **when a request reaches it** (`LazyMiddleware`), so
middleware on rarely used routes costs nothing at boot. A closure is wrapped in `CallableMiddleware`.

## Order

A request passes through, in this order:

1. Your outer middleware, in the order given to `$app->outerMiddleware()` (none by default; see
   [below](#failures-skip-the-way-back)).
2. `ErrorMiddleware`, added by the app: turns every failure below it into a response.
3. Your global middleware, in the order given to `$app->middleware()`.
4. `RoutingMiddleware`, added by the app: finds the route.
5. The group's middleware, outer group first.
6. The route's own middleware.
7. The handler.

<ArchifyDiagram name="middleware-order" title="The order middleware runs in, and where a missing route stops it" :height="760" />

The response comes back the same way in reverse. Here four middleware (`$global1`, `$global2`, `$group` and
`$route`) each note `<name> in` before they call `$next->handle($request)`, and `<name> out` after:

```php
$app->middleware($global1, $global2);

$app->group('/admin', static function (Router $routes) use ($handler, $route): void {
    $routes->get('/ping', $handler)->middleware($route);
}, middleware: [$group]);

// GET /admin/ping → global1 in, global2 in, group in, route in, handler,
//                   route out, group out, global2 out, global1 out
```

Group and route middleware run only for a request that matched a route. `GET /admin/other` matches none, so
it is a 404 and `group` and `route` never run (an unknown path under a protected group is a 404, not a 401).
Global middleware runs for every request.

## Failures skip the way back

A failure is an exception, and an exception does not travel back as a response. A 404, a 401 thrown by a
middleware and a 500 from the handler all unwind through the layers above them, and `ErrorMiddleware` turns
them into JSON outside the global middleware. A layer sees no response on that path: in the example above,
`GET /admin/other` is a 404, and the notes read `global1 in, global2 in` with nothing after them.

So an error response carries none of the headers your global middleware adds (the `x-request-id` of the
`RequestId` below, say). Register a middleware with `outerMiddleware()` when error responses need its headers:
it runs outside `ErrorMiddleware` and sees every response, a 404 or a 500 included.

```php
$app->outerMiddleware(static fn(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface
    => $next->handle($request)->withHeader('x-app', 'plumber'));
// GET /ok      → 200, x-app: plumber
// GET /missing → 404, x-app: plumber
// GET /boom    → 500, x-app: plumber
```

Outer middleware runs in registration order, before global middleware and before routing, so it sees no
`RouteMatch`. It must not throw: nothing outside it turns an exception into a response, so the runtime answers
with a bare 500. Keep it to headers (CORS, a request id, security headers); authentication and anything that can
fail belong in `middleware()`.

## Writing one

A middleware that decorates the request and the response:

```php
final readonly class RequestId implements MiddlewareInterface
{
    public const string ATTRIBUTE = 'request_id';

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $id = $request->getHeaderLine('x-request-id');
        if (preg_match('/^[\w-]{1,64}$/', $id) !== 1) {
            $id = bin2hex(random_bytes(8));
        }

        return $handler->handle($request->withAttribute(self::ATTRIBUTE, $id))->withHeader('x-request-id', $id);
    }
}

$app->middleware(RequestId::class);
$app->get('/ping', static fn(ServerRequestInterface $request): array => [
    'id' => $request->getAttribute(RequestId::ATTRIBUTE),
]);
// GET /ping with x-request-id: abc-1 → {"id":"abc-1"}, header x-request-id: abc-1
// GET /ping with no header           → a fresh id in both
// GET /nope                          → 404 with no x-request-id (see above)
```

The request is immutable: `withAttribute()` returns a new one, and that is the one to pass on. An attribute is
how middleware hands data to the handler, which reads it with `getAttribute()`.

A middleware can refuse a request by not calling `$handler`. The usual way is to throw `HttpException`, so
the answer is the same JSON as every other error:

```php
final readonly class RequireApiKey implements MiddlewareInterface
{
    public function __construct(
        #[\SensitiveParameter]
        private string $apiKey,
    ) {}

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $presented = preg_match('/^Bearer +(\S+)$/iD', $request->getHeaderLine('authorization'), $m) === 1
            ? $m[1]
            : null;

        // An empty key disables the routes rather than opening them.
        if ($this->apiKey === '' || $presented === null || !hash_equals($this->apiKey, $presented)) {
            throw new HttpException(401, headers: ['www-authenticate' => 'Bearer']);
        }

        return $handler->handle($request);
    }
}

// GET /admin/ping with no key            → 401, www-authenticate: Bearer
// GET /admin/ping with Bearer <the key>  → 200
```

Returning a response (`return $responder->json([...], 401)`) works too; it skips the layers inside, and
the layers outside see it as an ordinary response, with their headers.

Middleware that needs configuration gets an explicit container factory:

```php
$container->set(RequireApiKey::class, static fn(): RequireApiKey => new RequireApiKey((string) getenv('API_KEY')));
```

## Worker mode

In a [worker](/guide/runtimes) the app boots once and serves many requests. An **instance** passed to
`$app->middleware()` or to a route's `->middleware()` is one object for every request, and so is a class
bound with `$container->set()`. A property that changes in it (a counter, the signed-in user) is seen by the
next request: a middleware that does `++$this->seen` counts 1, then 2, where php-fpm counts 1 both times. A
class name the container autowires is built anew for each request.

Keep per-request state on the request: put it there with `withAttribute()`, as `RequestId` does, and let the
handler read it. The [container](/guide/container#worker-mode) has the full picture.

## Included

| Middleware | Does |
|---|---|
| `ErrorMiddleware` | Always outermost, added by the app. Renders every failure as JSON |
| `RoutingMiddleware` | Always innermost global, added by the app. Matches the route |
| `JsonBodyParser` | Opt-in. Decodes `application/json` and `+json` bodies into the parsed body |

### JsonBodyParser

```php
use Plumber\Middleware\JsonBodyParser;

$app->middleware(new JsonBodyParser(maxBytes: 65_536, maxDepth: 32));
$app->post('/echo', static fn(ServerRequestInterface $request): mixed => $request->getParsedBody());
```

It acts only on a request whose `Content-Type` is `application/json` or ends in `+json`
(`application/vnd.api+json`); parameters such as `; charset=utf-8` don't matter. Any other request passes
through, and its `getParsedBody()` stays `null`.

- reads at most `maxBytes` (default 128 KiB), whatever `Content-Length` claims, else **413**; a
  `Content-Length` above the limit is refused before a byte is read, and a smaller one is read in one call.
  Raise the limit with care on a public endpoint: keys chosen to collide in PHP's hash tables make decoding
  cost grow with the square of the body size (about 45 ms at 128 KiB, 2.5 s at 1 MiB);
- arrays nested `maxDepth` levels deep or more (default 64), malformed JSON, or JSON that isn't an object or array: **400**;
- integers beyond `PHP_INT_MAX` stay strings instead of losing precision as floats;
- a number out of range (`1e999`) is a **400**;
- an empty body passes through untouched.

```php
// POST {"id":12345678901234567890,"tags":["a"]} → 200 {"id":"12345678901234567890","tags":["a"]}
// POST [1]                                      → 200 [1]
// POST {oops                                    → 400 Malformed or too deeply nested JSON request body.
// POST "text"                                   → 400 The JSON request body must be an object or an array.
// POST {"a":1e999}                              → 400 The JSON request body holds a number out of range.
// POST a body over maxBytes                     → 413
// POST an empty body                            → 204 (the handler got null and returned it)
```

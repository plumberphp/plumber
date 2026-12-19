---
description: "Write PSR-15 middleware and pick where it runs: outer, global, group or route. Order of execution, how failures skip the way back, and JsonBodyParser."
---

# Middleware

Middleware is code that runs around a [handler](/guide/handlers). It receives the request and the next handler. It
can change the request, call `$next->handle($request)` to continue, change the response on the way back, or return
a response of its own and stop the request there. It is plain PSR-15: any
`Psr\Http\Server\MiddlewareInterface` works.

## Pick a tier

| Tier | Add it with | Runs for | Use it for |
|---|---|---|---|
| outer | `$app->outerMiddleware()` | every response, 404s and 500s included | headers only: CORS, a request id |
| global | `$app->middleware()` | every request that reaches routing | body parsing, logging |
| group | `group(…, middleware: […])` | requests that match a route in the group | authentication of a section |
| route | `$app->get(…)->middleware()` | requests that match that route | one-off behaviour |

Each takes an instance, a closure or a class name. A class name is resolved from the container when a request
reaches it, so middleware on rarely used routes costs nothing at boot.

```php
$app->middleware(RequestId::class, JsonBodyParser::class);

$app->group('/admin', static function (Router $routes): void {
    $routes->get('/ping', static fn(): array => ['ok' => true]);
}, middleware: [RequireApiKey::class]);

$app->get('/report', static fn(): array => ['total' => 3])->middleware(
    static fn(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface
        => $next->handle($request)->withHeader('cache-control', 'no-store'),
);
```

## Order

A request passes through the outer middleware, then `ErrorMiddleware` (added by the app: it turns every failure
below it into a JSON response), your global middleware, routing, the group's middleware (outer group first), the
route's, and the handler. The response comes back the same way in reverse.

<ArchifyDiagram name="middleware-order" title="The order middleware runs in, and where a missing route stops it" :height="760" />

Group and route middleware run only for a request that matched a route: an unknown path under a protected group
is a 404, not a 401.

A failure is an exception, not a response. A 404, a 401 thrown by a middleware and a 500 all unwind past your
global middleware to `ErrorMiddleware`, so an error response carries none of the headers it adds. Put headers that
every response needs in `outerMiddleware()`. It must not throw: nothing outside it turns an exception into a
response, and the runtime answers with a bare 500.

## Write one

The example app's `RequestId`:

<<< @/examples/app/src/Http/Middleware/RequestId.php

`withAttribute()` returns a new request, and that is the one to pass on: an attribute is how middleware hands data
to the handler, which reads it with `getAttribute()`.

To refuse a request, throw `HttpException`, so the answer is the same JSON as every other error:

<<< @/examples/app/src/Http/Middleware/RequireApiKey.php

A string can't be autowired, so a middleware with configuration gets a factory in `bootstrap.php`:

```php
$container->set(RequireApiKey::class, static fn(): RequireApiKey => new RequireApiKey((string) getenv('API_KEY')));
```

An instance, and a class bound with `set()`, serves every request of a worker. Keep state on the request, as
`RequestId` does: [Worker mode](/guide/worker-mode).

## JsonBodyParser

`JsonBodyParser` is the one opt-in middleware in core. It decodes a body whose `Content-Type` is
`application/json` or ends in `+json` into `$request->getParsedBody()`, and passes any other request through
untouched.

```php
$app->middleware(new JsonBodyParser(maxBytes: 65_536, maxDepth: 32));
```

- A body over `maxBytes` (default 128 KiB) is a **413**, checked before it is read when `Content-Length` says so.
  Raise the limit with care on a public endpoint: crafted keys make decoding cost grow with the square of the size.
- Malformed JSON, a nesting deeper than `maxDepth` (default 64), a number out of range, or JSON that isn't an
  object or array is a **400**.
- Integers beyond `PHP_INT_MAX` stay strings instead of losing precision as floats. An empty body passes untouched.

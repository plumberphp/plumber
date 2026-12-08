---
description: "PSR-15 middleware globally, per group or per route; writing one; JsonBodyParser."
---

# Middleware

Middleware is plain PSR-15. Add it globally, to a group, or to one route, as an instance, a closure, or
a class name:

```php
$app->middleware(RequestId::class, JsonBodyParser::class);            // global, outermost first

$app->group('/admin', $routes, middleware: [RequireApiKey::class]);   // a group

$app->get('/report', ...)->middleware(                                // one route
    static fn(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface
        => $next->handle($request)->withHeader('cache-control', 'no-store'),
);
```

A class name is resolved from the container **when a request reaches it** (`LazyMiddleware`), so
middleware on rarely used routes costs nothing at boot. A closure is wrapped in `CallableMiddleware`.

## Writing one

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
```

`ErrorMiddleware` is outermost, so a failure (a 404, a 401, a 500) is rendered outside the global middleware and
the response carries none of its headers: here, no `x-request-id`.

Middleware that needs configuration gets an explicit container factory:

```php
$container->set(RequireApiKey::class, static fn(): RequireApiKey => new RequireApiKey((string) getenv('API_KEY')));
```

::: tip Worker mode
Middleware instances can live across requests. Keep per-request state on the request (attributes), never
in properties.
:::

## Included

| Middleware | Does |
|---|---|
| `ErrorMiddleware` | Always outermost, added by the app. Renders every failure as JSON |
| `RoutingMiddleware` | Always innermost global, added by the app. Matches the route |
| `JsonBodyParser` | Opt-in. Decodes `application/json` and `+json` bodies into the parsed body |

### JsonBodyParser

```php
$app->middleware(new JsonBodyParser(maxBytes: 262_144, maxDepth: 32));
```

- reads at most `maxBytes` (default 1 MiB), whatever `Content-Length` claims, else **413**;
- arrays nested `maxDepth` levels deep or more (default 64), malformed JSON, or JSON that isn't an object or array: **400**;
- integers beyond `PHP_INT_MAX` stay strings instead of losing precision as floats;
- a number out of range (`1e999`) is a **400**;
- an empty body passes through untouched.

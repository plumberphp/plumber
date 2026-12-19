---
description: "Register routes, write path patterns, group routes, declare routes with attributes, and build URLs from route names."
---

# Routing

A route ties an HTTP method and a path pattern to a handler. The router picks the first route whose method and
path match, and passes the values it read from the path to the handler as parameters
([Handlers](/guide/handlers)).

## Registering routes

```php
$app->get('/ping', static fn(): string => 'pong');
$app->post('/users', [UserController::class, 'store']);
$app->put('/users/{id:\d+}', [UserController::class, 'update']);
$app->any('/webhook', WebhookHandler::class);                       // all seven methods
$app->map([Method::Get, Method::Post], '/search', SearchHandler::class); // a chosen set
```

A handler is a closure, a `[Class::class, 'method']` pair, or the name of an invokable class, which the
[container](/guide/container) builds when the route is hit. Each call returns the route, for `name()` and
`middleware()`.

## Path syntax

A path is literal text with placeholders in braces. After a colon a placeholder carries a **constraint**, a
regular expression the text must match.

| Pattern | Matches |
|---|---|
| `/users/{id}` | one segment: `/users/42`, `/users/abc` |
| `/users/{id:\d+}` | a constrained segment: `/users/42` only |
| `/posts/{slug?}` | an optional segment: `/posts` and `/posts/hello` |
| `/files/{path:.+}` | a catch-all spanning slashes: `/files/a/b/c.txt` |
| `/report.{format}` | a placeholder inside a segment |

An optional placeholder that is absent from the request is absent from the parameters, so the handler parameter
needs a default or a nullable type. Without one, the request is a logged 500:

```php
$app->get('/posts/{slug?}', static fn(?string $slug = null): array => ['slug' => $slug]);
// GET /posts → {"slug":null}      GET /posts/hello → {"slug":"hello"}
```

Matching runs on the percent-encoded path: write `/caf%C3%A9`, not `/café`; values arrive decoded. A route that
cannot work (a broken constraint, a bad parameter name) throws `InvalidArgumentException` at boot.

::: warning Decoded parameters
Any parameter can carry `/`, `..` and NUL (`%2F`, `%2e%2e`, `%00`). Constrain it (`{id:[A-Za-z0-9_-]+}`), or
check it with `realpath()` and a base directory before it touches the filesystem.
:::

`/users/` and `/users` are different paths, with no redirect between them.

## Which route wins

**The first registered route that matches wins.** Register `/users/me` before `/users/{id}`:

```php
$app->get('/users/me', static fn(): array => ['me' => true]);
$app->get('/users/{id:\d+}', static fn(int $id): array => ['id' => $id]);
```

The route is chosen by method and path alone, before the handler's types are read, so `/users/{id}` followed by
`/users/{name}` can't both be reached, and `$app->run()` refuses that table at boot. Put the difference in the
path (`{id:\d+}` against `{name}`). `$app->router->compile()` runs the same check in a test.

## Methods

- A `GET` route also answers `HEAD`, with the headers and no body.
- A path that exists under other methods answers **405** with an `Allow` header.
- A path that exists under no method answers **404**. A method Plumber doesn't know answers **501**.
- `OPTIONS` is never answered for you: register it with `map(Method::Options, …)` or `any()`.

## Groups

A group shares a path prefix and middleware with the routes registered inside it. Groups nest.

```php
$app->group('/admin', static function (Router $routes): void {
    $routes->delete('/users/{id:\d+}', [UserController::class, 'destroy']);
    $routes->group('/reports', static function (Router $routes): void {
        $routes->get('/daily', [ReportController::class, 'daily']);
    });
}, middleware: [RequireApiKey::class]);
// DELETE /admin/users/7 and GET /admin/reports/daily both run RequireApiKey
```

Register on the `Router` the closure receives, not on `$app`.

## Attribute routes

A `#[Route]` attribute on a controller method registers it. The attribute is repeatable, and its `middleware`
takes class names:

```php
final readonly class UserController
{
    #[Route(Method::Get, '/users/{id:\d+}', name: 'users.show')]
    public function show(int $id): array
    {
        return ['id' => $id];
    }
}

$app->controllers(UserController::class);
```

`controllers()` throws `LogicException` for a class with no `#[Route]` method, and inside `group()` adds the
group's prefix and middleware. With many controllers, generate the list at build time: [Codegen](/codegen/).

## Named routes and URLs

Name a route, then build its URL instead of writing the path twice:

```php
$app->get('/users/{id:\d+}', [UserController::class, 'show'])->name('users.show');

$app->router->url('users.show', ['id' => 42]);                     // /users/42
$app->router->url('users.show', ['id' => 42, 'fields' => 'name']); // /users/42?fields=name
```

Keys that aren't placeholders become the query string. In a service or handler, ask for `RouterInterface` instead
of `$app`. `url()` throws for an unknown name or a missing parameter (a defect, so a 500), and two routes can't
share a name.

<ArchifyDiagram name="route-matching" title="How the router finds a route" :height="540" />

Routes compile once. With distinct literal prefixes, a lookup costs the same whatever the route count
([benchmarks](/reference/benchmarks)).

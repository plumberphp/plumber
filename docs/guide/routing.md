---
description: "Route registration, path syntax, matching order, groups, attribute routes, named routes and URLs."
---

# Routing

## Registering routes

```php
$app->get('/users', [UserController::class, 'index']);
$app->post('/users', [UserController::class, 'store']);
$app->put('/users/{id:\d+}', ...);
$app->patch('/users/{id:\d+}', ...);
$app->delete('/users/{id:\d+}', ...);
$app->any('/webhook', ...);                               // every method
$app->map([Method::Get, Method::Post], '/search', ...);  // a chosen set
```

A handler is a closure, a `[Class::class, 'method']` pair, or an invokable class name. Classes are
built by the [container](/guide/container) when the route is hit.

## Path syntax

| Pattern | Matches |
|---|---|
| `/users/{id}` | one segment: `/users/42`, `/users/abc` |
| `/users/{id:\d+}` | a constrained segment: `/users/42` only |
| `/posts/{slug?}` | an optional segment: `/posts` and `/posts/hello` |
| `/archive/{year?:\d{4}}` | optional and constrained |
| `/files/{path:.+}` | a catch-all spanning slashes: `/files/a/b/c.txt` |
| `/report.{format}` | a placeholder inside a segment |

Matching runs on the percent-encoded path, so write a literal the way a request carries it: `/caf%C3%A9`,
not `/café`. Parameter values arrive decoded. A constraint is a PCRE fragment, compiled when the route is
registered. Registration throws `InvalidArgumentException`, at boot and not on a request, for a broken
constraint, for a literal no request path can contain (a space, a non-ASCII character, a stray `%`), for a `{`
or `}` outside a placeholder, and for a parameter name that is not a letter or underscore followed by
letters, digits or underscores.

::: warning Decoded parameters
Any parameter, not only a catch-all like `/files/{path:.+}`, can carry `/`, `..` and NUL (`%2F`, `%2e%2e`,
`%00`). Constrain it (`{id:[A-Za-z0-9_-]+}`), or resolve it with `realpath()` and check the base directory
before it touches the filesystem. See [handlers](/guide/handlers).
:::

There are no implicit redirects: `/users/` and `/users` are different paths.

## Which route wins

**The first registered route that matches wins.** Register `/users/me` before `/users/{id}` if both
should exist. This order holds however the routes are indexed internally (see [how matching
works](#how-matching-works)).

## Method handling

- A `GET` route also answers `HEAD`.
- A path that exists under other methods answers **405** with an `Allow` header.
- A path that exists under no method answers **404**.
- A method outside `GET HEAD POST PUT PATCH DELETE OPTIONS` answers **501**.

## Groups

Groups share a path prefix and middleware, and nest:

```php
$app->group('/admin', static function (Router $routes): void {
    $routes->delete('/users/{id:\d+}', [UserController::class, 'destroy'])->name('admin.users.destroy');

    $routes->group('/reports', static function (Router $routes): void {
        $routes->get('/daily', [ReportController::class, 'daily']);
    });
}, middleware: [RequireApiKey::class]);
```

## Attribute routes

```php
use Plumber\Http\Enum\Method;
use Plumber\Routing\Attribute\Route;

final readonly class UserController
{
    #[Route(Method::Get, '/users/{id:\d+}', name: 'users.show')]
    public function show(int $id): User { /* ... */ }

    #[Route([Method::Put, Method::Patch], '/users/{id:\d+}', middleware: [RequireApiKey::class])]
    public function update(int $id, ServerRequestInterface $request): User { /* ... */ }
}

$app->controllers(UserController::class);
```

`controllers()` throws `LogicException` for a class that has no method with a `#[Route]` attribute (check the
import: it is `Plumber\Routing\Attribute\Route`, not `Plumber\Routing\Route`).

## Named routes and URLs

```php
$app->get('/users/{id:\d+}', ...)->name('users.show');

$router->url('users.show', ['id' => 42]);                 // /users/42
$router->url('users.show', ['id' => 42, 'fields' => 'name']); // /users/42?fields=name — unknown keys become the query
```

Ask for `RouterInterface` in a constructor or handler to get the app's router. An unknown name or a missing
required parameter throws `InvalidArgumentException`. A parameter value is percent-encoded, a `.` or `..` one
as `%2E` and `%2E%2E`, so it stays a value wherever the URL goes.

## How matching works

<ArchifyDiagram name="route-matching" title="How the router finds a route" :height="540" />

Routes compile once. Per HTTP method, a lazily built table holds:

1. **static paths** in a hash map;
2. **dynamic routes grouped by literal prefix**, the segments before the first placeholder
   (`/api/v1/users/{id}` → `api/v1/users`), each group combined into alternation regexes of up to 64
   routes tagged with `(*MARK)`;
3. routes whose constraint has its own capture groups, matched one by one.

A lookup tries only the groups for the request path's own prefixes, and keeps the lowest registration
index, so the result is what a naive "try every route in order" loop would return. In worker mode the
tables are built once per worker. See the [benchmarks](/reference/benchmarks#routing).

A segment with two or more default placeholders (`/{name}.{ext}`, `/{slug}-{id}`, `/{a}-{b}.json`) is
matched in linear time, and cut the way greedy groups would: every placeholder as long as the rest still
fits (`archive.tar.gz` → `name` = `archive.tar`, `ext` = `gz`). A segment that mixes several
placeholders with a constraint, or with an optional `/{x?}`, stays a plain regex: keep such constraints
from matching the text around them (`{id:\d+}` after `-` is fine, `{a:[a-z-]+}-{b}` backtracks).

A constraint that makes PCRE hit its backtracking or JIT stack limit is an error (a logged 500), never
a silent "no match".

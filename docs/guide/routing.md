---
description: "Route registration, path syntax, matching order, groups, attribute routes, named routes and URLs."
---

# Routing

A route ties an HTTP method and a path pattern to a handler. For each request the router picks the first
route whose method and path match, and gives the values it read from the path to the handler as
parameters. What the handler receives and returns is on [handlers](/guide/handlers).

## Registering routes

```php
use Plumber\App;
use Plumber\Http\Enum\Method;

$app = new App();

$app->get('/ping', static fn(): string => 'pong');
$app->post('/users', [UserController::class, 'store']);
$app->put('/users/{id:\d+}', [UserController::class, 'update']);
$app->patch('/users/{id:\d+}', [UserController::class, 'update']);
$app->delete('/users/{id:\d+}', [UserController::class, 'destroy']);
$app->any('/webhook', WebhookHandler::class); // all seven methods
$app->map([Method::Get, Method::Post], '/search', SearchHandler::class); // a chosen set
```

A handler is one of:

- a closure;
- a `[Class::class, 'method']` pair;
- the name of an invokable class (one with an `__invoke()` method).

The [container](/guide/container) builds the class when the route is hit. A class it autowires is built
anew for every request.

Every method above returns the `Route`, which has `name()` and `middleware()` (see [named
routes](#named-routes-and-urls) and [middleware](/guide/middleware)).

## Path syntax

A path is literal text with placeholders in braces. A placeholder is a **parameter**: the router reads the
text at that position and hands it to the handler under the placeholder's name. After a colon a placeholder
can carry a **constraint**, a regular expression (PCRE) the text must match.

| Pattern | Matches |
|---|---|
| `/users/{id}` | one segment: `/users/42`, `/users/abc` |
| `/users/{id:\d+}` | a constrained segment: `/users/42` only |
| `/posts/{slug?}` | an optional segment: `/posts` and `/posts/hello` |
| `/archive/{year?:\d{4}}` | optional and constrained |
| `/files/{path:.+}` | a catch-all spanning slashes: `/files/a/b/c.txt` |
| `/report.{format}` | a placeholder inside a segment |

An optional placeholder that is absent from the request is absent from the parameters, so the handler
parameter needs a default or a nullable type:

```php
$app->get('/posts/{slug?}', static fn(?string $slug = null): array => ['slug' => $slug]);
// GET /posts       → {"slug":null}
// GET /posts/hello → {"slug":"hello"}
```

With `string $slug` and no default, `GET /posts` is a logged 500: the handler asked for something the route
did not give it.

Matching runs on the percent-encoded path, so write a literal the way a request carries it: `/caf%C3%A9`,
not `/café`. Parameter values arrive decoded.

A route that cannot work is refused when it is registered, at boot and not on a request. Registration throws
`InvalidArgumentException` for a broken constraint, a literal no request path can contain (a space, a
non-ASCII character, a stray `%`), a `{` or `}` outside a placeholder, and a parameter name that is not a
letter or underscore followed by letters, digits or underscores:

```php
$app->get('/café', $handler);    // Invalid route pattern /café: write "/café" percent-encoded as "/caf%C3%A9", ...
$app->get('/u/{id:(}', $handler); // Invalid route pattern /u/{id:(}: missing closing parenthesis
$app->get('/u/{1a}', $handler);   // Invalid route pattern /u/{1a}: invalid parameter name 1a.
```

::: warning Decoded parameters
Any parameter, not only a catch-all like `/files/{path:.+}`, can carry `/`, `..` and NUL (`%2F`, `%2e%2e`,
`%00`). Constrain it (`{id:[A-Za-z0-9_-]+}`), or resolve it with `realpath()` and check the base directory
before it touches the filesystem. See [handlers](/guide/handlers).
:::

There are no implicit redirects: `/users/` and `/users` are different paths. A trailing slash in a
registered path is dropped (`$app->get('/ping/', …)` serves `/ping`), so a request for `/ping/` is a 404.

## Which route wins

**The first registered route that matches wins.** Register `/users/me` before `/users/{id}` if both
should exist:

```php
$app->get('/users/me', static fn(): array => ['me' => true]);
$app->get('/users/{id:\d+}', static fn(int $id): array => ['id' => $id]);
```

This order holds however the routes are indexed internally (see [how matching
works](#how-matching-works)).

The route is chosen by its path and method alone, before the handler's parameter types are looked at. If the
handler's type then rejects the value, the answer is a 404 and the next route is not tried:

```php
// Wrong: the first route matches /users/abc, then int rejects "abc". A 404, never the second route.
$app->get('/users/{id}', static fn(int $id): array => ['id' => $id]);
$app->get('/users/{name}', static fn(string $name): array => ['name' => $name]);
```

Put the difference in the path instead, and both routes work:

```php
$app->get('/users/{id:\d+}', static fn(int $id): array => ['id' => $id]);
$app->get('/users/{name}', static fn(string $name): array => ['name' => $name]);
// GET /users/7 → id 7, GET /users/abc → name "abc"
```

`/users/042` still matches `\d+` and is then a 404: `042` is not a canonical integer (see
[handlers](/guide/handlers#arguments)).

## Method handling

- A `GET` route also answers `HEAD`, with the headers of the `GET` response and no body.
- A path that exists under other methods answers **405** with an `Allow` header.
- A path that exists under no method answers **404**.
- A method outside `GET HEAD POST PUT PATCH DELETE OPTIONS` answers **501**.

`OPTIONS` is not answered for you: an `OPTIONS` request to a path with no `OPTIONS` route is a 405. Register
it with `map(Method::Options, …)` or `any()`.

```php
$app->get('/users', $list);
$app->post('/users', $create);
// PUT /users      → 405, Allow: GET, HEAD, POST
// GET /nothing    → 404
// PROPFIND /users → 501
```

## Groups

A group shares a path prefix and middleware with the routes registered inside it. Groups nest, and slashes at
the edges of a prefix or path are normalised.

```php
use Plumber\Routing\Router;

$app->group('/admin', static function (Router $routes): void {
    $routes->delete('/users/{id:\d+}', [UserController::class, 'destroy'])->name('admin.users.destroy');

    $routes->group('/reports', static function (Router $routes): void {
        $routes->get('/daily', [ReportController::class, 'daily']);
    });
}, middleware: [RequireApiKey::class]);
// DELETE /admin/users/7 and GET /admin/reports/daily both run RequireApiKey
```

Inside the closure, register routes on the `$routes` argument: it is the app's router with the prefix and the
middleware applied. `$routes->controllers(...)` takes them too (see below).

## Attribute routes

A `#[Route]` attribute on a controller method is another way to register it:

```php
use Plumber\Http\Enum\Method;
use Plumber\Routing\Attribute\Route;
use Psr\Http\Message\ServerRequestInterface;

final readonly class UserController
{
    #[Route(Method::Get, '/users/{id:\d+}', name: 'users.show')]
    public function show(int $id): array
    {
        return ['id' => $id];
    }

    #[Route([Method::Put, Method::Patch], '/users/{id:\d+}', middleware: [RequireApiKey::class])]
    public function update(int $id, ServerRequestInterface $request): array
    {
        return ['id' => $id, 'changes' => $request->getParsedBody()];
    }
}

$app->controllers(UserController::class);
```

The attribute is repeatable: put two on one method to serve two paths. Its `middleware` takes class names
only.

`controllers()` registers the class as the route's handler, so the container builds the controller and
injects its constructor. It throws `LogicException` for a class with no `#[Route]` method (check the
import: it is `Plumber\Routing\Attribute\Route`, not `Plumber\Routing\Route`).

With many controllers, do not list them by hand: `plumber-codegen routes src/Http src/Generated/routes.php` compiles
the attributes at build time, and bootstrap says `(require __DIR__ . '/src/Generated/routes.php')($app)`, with no
reflection at boot (see [Codegen](/codegen/#routes-without-a-controller-list)).

Inside a group, `controllers()` adds the group's prefix and middleware:

```php
$app->group('/v1', static fn(Router $routes) => $routes->controllers(UserController::class));
// GET /v1/users/7
```

## Named routes and URLs

Give a route a name, then build its URL from the name instead of writing the path twice:

```php
$app->get('/users/{id:\d+}', [UserController::class, 'show'])->name('users.show');

$app->router->url('users.show', ['id' => 42]);                  // /users/42
$app->router->url('users.show', ['id' => 42, 'fields' => 'name']); // /users/42?fields=name
```

Keys that are not placeholders become the query string. Inside a service or a handler, ask for
`RouterInterface` instead of reaching for `$app`:

```php
use Plumber\Http\Responder;
use Plumber\Routing\Contract\RouterInterface;
use Psr\Http\Message\ResponseInterface;

final readonly class CreateUser
{
    public function __construct(
        private Responder $respond,
        private RouterInterface $router,
    ) {}

    public function __invoke(): ResponseInterface
    {
        $id = 7; // from your repository

        return $this->respond->json(['id' => $id], 201, [
            'location' => $this->router->url('users.show', ['id' => $id]),
        ]);
    }
}
```

An optional placeholder you leave out is omitted with its slash: `url('posts.show')` for `/posts/{slug?}` gives
`/posts`. A parameter value is percent-encoded, a `.` or `..` one as `%2E` and `%2E%2E`, so it stays a value
wherever the URL goes.

`url()` throws `InvalidArgumentException` for an unknown name, and for a required parameter that is missing or
empty (`Missing route parameter id.`). That is a defect in the calling code, so it surfaces as a 500. If two
routes share a name, the first registered one is used.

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

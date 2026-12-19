---
name: plumber-php
description: Builds JSON APIs with the plumberphp/core micro-framework (PHP 8.5, PSR-7/11/14/15/17). Use when writing or reviewing a Plumber PHP app's bootstrap.php, routes, controllers, handlers, middleware, container bindings, extensions or entry scripts; or when adding a dependency to a class. Each installed plumberphp/* package ships its own skill (plumberphp/events, plumberphp/database, plumberphp/frankenphp, plumberphp/codegen, plumberphp/mcp, plumberphp/rabbitmq, plumberphp/redis).
metadata:
  author: Nandor Dudas
  version: '2026.12.18'
---

# plumber-php

A Plumber PHP app is `bootstrap.php` (the **composition root**: the only file that names concrete classes; it
creates the `Container` and the `App`, binds interfaces, registers middleware, routes and extensions, and returns
`$app`) plus small classes that declare their dependencies as constructor parameters typed with interfaces. The
container builds them (**autowiring**). Entry scripts only pick a **runtime**: `public/index.php` calls
`$app->run()` (`SapiRuntime`), a FrankenPHP `worker.php` `$app->run(new FrankenPhpWorkerRuntime())`. `run()` also
routes PHP warnings and fatals to the logger and checks the route table at boot.

Expected failures are `Result` values (plumberphp/result-php); defects throw. Guide: https://plumberphp.dev/

## A whole app

```php
// bootstrap.php
declare(strict_types=1);

use Plumber\{App, Container\Container, Middleware\JsonBodyParser};

require __DIR__ . '/vendor/autoload.php';

$container = new Container();
$container->set(UserRepositoryInterface::class, static fn(): UserRepositoryInterface => new InMemoryUserRepository());

$app = new App($container, debug: filter_var(getenv('APP_DEBUG'), FILTER_VALIDATE_BOOL));

$app->middleware(JsonBodyParser::class);          // global, outermost first
$app->controllers(UserController::class);          // the #[Route] methods
$app->get('/up', static fn(): array => ['status' => 'ok']);

return $app;
```

```php
// public/index.php
use Plumber\App;

/** @var App $app */
$app = require dirname(__DIR__) . '/bootstrap.php';
$app->run();
```

Read [references/api.md](references/api.md) before using an API you haven't used in this session, and
[references/testing.md](references/testing.md) for runtimes, worker loops and service doubles. Each installed
package ships its own skill (`plumber-events`, `plumber-database`, `plumber-frankenphp`, `plumber-codegen`,
`plumber-mcp`, `plumber-rabbitmq`, `plumber-redis`). When `plumberphp/mcp` is connected, ask the running app
instead of guessing from source (`plumber-mcp`).

## Adding a dependency to a class

1. **Add a constructor parameter** typed with the narrowest interface that does the job (`RouterInterface` for URLs,
   `EventDispatcherInterface`, `Responder`, `LoggerInterface`, your own `FooRepositoryInterface`).
2. **Bind it in bootstrap.php** if it is an interface or needs configuration:
   `$container->set(FooInterface::class, static fn(Container $c): FooInterface => …)`. A concrete class whose
   parameters are all resolvable needs no binding.
3. **Optional dependency**: `?FooInterface $foo = null` gets the binding if there is one, else `null`. Interfaces
   only: a concrete class is always built, so one the container can't build fails instead of becoming `null`.

The container stays in bootstrap.php: no `Container::getInstance()`, no class that stores the container or the
`App` to pull services out. Inject `ContainerInterface` only into code whose job is turning class names into
objects (a plugin loader, as core's `LazyMiddleware` does). Tests use `$app->container` from outside. A costly
service few requests use can return a lazy proxy from its `set()` factory (`references/api.md`).

## Writing an endpoint

1. **Route it.** Attribute routes on a controller method, registered with `$app->controllers(…)`, or
   `$app->get('/path', $handler)`. Constrain placeholders: `{id:\d+}`.
2. **Take arguments by name and type**: route parameters by name, cast to the declared type (a value that doesn't
   fit is a 404), the request as `ServerRequestInterface`, any container service. Parse a body or query once, in
   the controller, into a value object (`NewUser::fromInput($body)`, a `Result<NewUser, InvalidInput>`); an `array`
   parameter is for data that really is a map.
3. **Return the response.** An array or `JsonSerializable` is 200 JSON, a string 200 text, `null` 204, a
   `ResponseInterface` passes through. A `Result` is refused (a 500, logged): map it with `->match()`. `Responder`
   gives another status or headers.
4. **Answer expected failures.** Domain code returns `Result` with typed errors; the controller maps each error
   class to a status. `throw new HttpException(Status::NotFound, '…')` (`Plumber\Http\Exception\HttpException`) works from
   anywhere in the pipeline. Any other exception is a 500, logged, with no details sent (unless `debug: true`).

**A controller with a `Result` and its error path:**

```php
use Plumber\{Http\Enum\Method, Http\Enum\Status, Http\Responder, Routing\Attribute\Route, Routing\Contract\RouterInterface};

final readonly class UserController
{
    public function __construct(
        private UserRepositoryInterface $users,
        private Responder $respond,
        private RouterInterface $router,
    ) {}

    #[Route(Method::Get, '/users/{id:\d+}', name: 'users.show')]
    public function show(int $id): ResponseInterface
    {
        return $this->users->find($id)->match(
            ok: fn(User $user) => $this->respond->json($user),
            err: fn(UserNotFound $e) => $this->respond->json(['error' => "User {$e->id} not found."], Status::NotFound),
        );
    }

    #[Route(Method::Post, '/users', name: 'users.store')]
    public function store(ServerRequestInterface $request, RegisterUser $register): ResponseInterface
    {
        return NewUser::fromInput((array) $request->getParsedBody())->andThen($register)->match(
            ok: fn(User $user) => $this->respond->json($user, Status::Created, [
                'location' => $this->router->url('users.show', ['id' => $user->id]),
            ]),
            err: fn(InvalidInput|EmailTaken $e) => match (true) {
                $e instanceof InvalidInput => $this->respond->json(['errors' => $e->errors], Status::UnprocessableContent),
                $e instanceof EmailTaken => $this->respond->json(['error' => 'Already registered.'], Status::Conflict),
            },
        );
    }
}
```

`GET /users/9` for a missing user answers `404 {"error":"User 9 not found."}`; `/users/abc` fails `\d+`: `404
{"error":"Not Found"}`; `DELETE /users/1`: `405` with `Allow`.

**Query string**: `$request->getQueryParams()`; validate it in the handler and `throw new HttpException(Status::UnprocessableContent, '…')` for
a bad value (`?limit=500` answers `422 {"error":"…"}`).

## Middleware

Plain PSR-15. It either answers itself (a **short-circuit**) or calls `$handler->handle()` and may change the
response. Per-request data goes on the request with `withAttribute()`:

```php
use Plumber\Http\Enum\Status;
use Plumber\Http\Exception\HttpException;
use Psr\Http\Server\MiddlewareInterface;

final readonly class RequireApiKey implements MiddlewareInterface
{
    public function __construct(#[\SensitiveParameter] private string $apiKey) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // An empty key (API_KEY unset) refuses every request: it must not accept one that sends no header.
        if ($this->apiKey === '' || !hash_equals($this->apiKey, $request->getHeaderLine('x-api-key'))) {
            throw new HttpException(Status::Unauthorized, 'Missing or wrong API key.'); // short-circuit
        }

        return $handler->handle($request);
    }
}

// bootstrap.php: the key is configuration, so it needs a factory; then guard one group of routes
$container->set(RequireApiKey::class, static fn(): RequireApiKey => new RequireApiKey((string) getenv('API_KEY')));
$app->group('/admin', static function (Router $routes): void {
    $routes->get('/stats', static fn(): array => ['users' => 1]);
}, middleware: [RequireApiKey::class]);
```

`GET /admin/stats` answers `401` without the header, `200` with it.

## Test an endpoint

`$app->handle()` takes a PSR-7 request, so a test needs no server:

```php
use Plumber\Http\Factory\HttpFactory;

it('creates a user', function (): void {
    $app = require __DIR__ . '/../bootstrap.php';
    $factory = new HttpFactory();
    $request = $factory->createServerRequest('POST', '/users')
        ->withHeader('Content-Type', 'application/json')
        ->withBody($factory->createStream('{"name":"Ada","email":"ada@example.com"}'));

    $response = $app->handle($request);

    expect($response->getStatusCode())->toBe(201);
    expect($response->getHeaderLine('Location'))->toBe('/users/1');
});
```

Swap a service with `$app->container->set(…)` before the first request (the latest registration of an id wins):

```php
it('answers 404 for a missing user', function (): void {
    $app = require __DIR__ . '/../bootstrap.php';
    $app->container->set(UserRepositoryInterface::class, static fn(): UserRepositoryInterface => new InMemoryUserRepository());

    $response = $app->handle(new HttpFactory()->createServerRequest('GET', '/users/9'));

    expect($response->getStatusCode())->toBe(404);
    expect((string) $response->getBody())->toBe('{"error":"User 9 not found."}');
});
```

`createServerRequest()` does not read the query string of the URI: add it with
`->withQueryParams(['limit' => '5'])`. The runtime does that itself from `$_GET`.

## Review checklist

- Concrete classes are named only in bootstrap.php; services arrive through constructor or handler parameters.
- Configuration (keys, DSNs) reaches a class through a `set()` factory, not `getenv()` inside the class.
- Expected failures are `Result` errors mapped to statuses in the controller; no internal exception message is
  returned. Long-lived objects keep no per-request state (`plumber-frankenphp`).

## Gotchas

- **First match wins**: register `/users/me` before `/users/{id}`. A route that repeats an earlier one's method and
  path pattern, or its name, is never reached: `$app->run()` throws `LogicException` at boot.
- **Autowiring order** per constructor parameter: a binding, then the default, then an autowirable class, then
  `null` for a nullable builtin, else an error. So `DateTimeZone $tz = new DateTimeZone('UTC')` keeps UTC until
  something binds `DateTimeZone`. `?FooInterface $foo` without a default and unbound is an error: write `= null`.
  A `string $apiKey` can't be autowired: the class needs a `set()` factory.
- **Bind yours before `extend()`**: an extension binds its services with `fallback()`, which skips an id that
  already has a binding. Bound after, yours replaces the binding but not what the extension already built from it.
- **JSON bodies need `JsonBodyParser`**: `getParsedBody()` is `null` for `application/json` until bootstrap.php
  registers `$app->middleware(JsonBodyParser::class)`.
- **Group and route middleware never see a 404 or 405** (they run after routing). Middleware that must see every
  request (a request id, access log) goes in `$app->middleware()`.
- **Middleware order**: `$app->middleware(A::class, B::class)` runs A outside B. Error responses (a 404, an
  `HttpException`, a 500) skip global middleware, so their headers are missing. Headers every response needs (CORS,
  a request id) go in `$app->outerMiddleware()`, which runs outside error handling and must not throw.
- **Headers and cookies go on the response** (`->withHeader()`, `->withAddedHeader('Set-Cookie', …)`), never
  through `header()` or `setcookie()`: an error response drops those, and a test's `$app->handle()` never sees them.
- **Route parameters arrive percent-decoded and client-controlled**: any parameter can hold `/`, `..` and NUL.
  Before using one as a file path, `realpath()` it and check the base directory, or constrain it:
  `{id:[A-Za-z0-9_-]+}`.
- **Write a route path the way a request carries it**: literals percent-encoded (`/caf%C3%A9`), parameter names
  starting with a letter or underscore. A space, non-ASCII, a stray `%`, or a `{` / `}` outside a placeholder throws
  `InvalidArgumentException` at registration.
- **`#[Route]` is `Plumber\Routing\Attribute\Route`**, not `Plumber\Routing\RouteDefinition` (the registered
  route): a controller with no `#[Route]` method makes `controllers()` throw `LogicException`.
- **`GET` routes answer `HEAD`**; a known path with another method answers 405 with `Allow`.

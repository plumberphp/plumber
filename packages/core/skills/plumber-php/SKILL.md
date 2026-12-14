---
name: plumber-php
description: Builds JSON APIs with the plumberphp/core micro-framework (PHP 8.5, PSR-7/11/14/15/17). Use when writing or reviewing a Plumber PHP app's bootstrap.php, routes, controllers, handlers, middleware, container bindings, extensions or entry scripts; or when adding a dependency to a class. Each installed plumberphp/* package ships its own skill (plumberphp/events, plumberphp/database, plumberphp/frankenphp, plumberphp/codegen, plumberphp/mcp, plumberphp/rabbitmq, plumberphp/redis).
metadata:
  author: Nandor Dudas
  version: '2026.12.14'
---

# plumber-php

A Plumber PHP app is a **composition root** plus small classes that ask for what they need:

- `bootstrap.php` is the **composition root**: the only file that names concrete classes. It creates the
  `Container` and the `App`, binds interfaces, registers middleware (`JsonBodyParser` for JSON bodies), routes
  and listeners, and returns `$app`.
- Everything else (controllers, use cases, middleware, listeners, repositories) declares its dependencies
  as **constructor parameters** typed with interfaces. The container builds it (**autowiring**).
- Entry scripts only pick a **runtime**, the part that reads the request and sends the response:
  `public/index.php` runs `new SapiRuntime()->run(require dirname(__DIR__) . '/bootstrap.php')`, a FrankenPHP
  `worker.php` runs `FrankenPhpWorkerRuntime`.

Expected failures are `Result` values (plumberphp/result-php); defects throw.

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
use Plumber\Runtime\SapiRuntime;

require dirname(__DIR__) . '/vendor/autoload.php';

new SapiRuntime()->run(require dirname(__DIR__) . '/bootstrap.php');
```

Read the references when the task needs them:

- [references/api.md](references/api.md): App, routing syntax, handler arguments and return values,
  Responder, HttpException, middleware, container, extensions, runtimes. Read it before using an API you
  haven't used in this session.
- Packages: the `plumber-events`, `plumber-database`, `plumber-frankenphp`, `plumber-codegen`, `plumber-mcp`,
  `plumber-rabbitmq` and `plumber-redis` skills, shipped in each package's `skills/` folder.

## Ask the running app

When `plumberphp/mcp` is installed and its server is connected, ask the app instead of guessing from
source: the `plumber-mcp` skill says which tool answers what.

## Adding a dependency to a class

1. **Add a constructor parameter** typed with the narrowest interface that does the job:
   `RouterInterface` for URLs, `EventDispatcherInterface` for events (with `plumberphp/events`), `Responder` for responses,
   `LoggerInterface` for logs, your own `FooRepositoryInterface` for storage.
2. **Bind it in bootstrap.php** if it is an interface or needs configuration:
   `$container->set(FooInterface::class, static fn(Container $c): FooInterface => …)`.
   A concrete class whose parameters are all resolvable needs no binding: it is autowired.
3. **Optional dependency**: `?FooInterface $foo = null` gets the binding if there is one, else `null`. This
   works for interfaces only: a concrete class is always built, so one the container cannot build fails
   instead of becoming `null`.

Done when: the class reads its dependencies from properties set by its constructor, and every
interface it asks for is bound in bootstrap.php.

The container stays in bootstrap.php. There is no `Container::getInstance()`; a class that stores the
container or the `App` and pulls services out of it hides its dependencies and makes tests build the
whole app. Inject `ContainerInterface` only into code whose job is turning class names into objects (a
plugin loader, a dispatcher), as core's `LazyMiddleware` does. Tests use `$app->container` from
outside.

A service that is expensive to build and used by few requests can return a lazy proxy
(`ReflectionClass::newLazyProxy()`) from its `set()` factory; see `references/api.md`. Stateless
singletons only.

## Writing an endpoint

1. **Route it.** Attribute routes on a controller method, registered with `$app->controllers(…)`, or
   `$app->get('/path', $handler)` in bootstrap.php. Constrain placeholders: `{id:\d+}`.
2. **Take arguments by name and type.** Route parameters by name, cast to the declared type
   (`int $id`; a value that doesn't fit is a 404). The request as `ServerRequestInterface`. Any service
   the container has, per call.
   Don't pass the body or query on as an `array`: parse it once, at the controller, into a value object
   (`NewUser::fromInput($body)`, a `Result<NewUser, InvalidInput>`) and give that to the use case or repository.
   An `array` parameter is for data that really is a map (JSON payloads, headers, SQL params).
3. **Return the response.** An array or `JsonSerializable` becomes 200 JSON, a string 200 text, `null`
   204, a `ResponseInterface` passes through. A `Result` is refused (a 500, logged): map it with `->match()`.
   Use `Responder` for another status or headers.
4. **Answer expected failures.** Domain code returns `Result` with typed errors; the controller turns each
   error type into a status with `->match()` and a `match (true)` over the error classes.
   `throw new HttpException(404, '…')` (`Plumber\Http\Exception\HttpException`) works from anywhere in the
   pipeline. Any other exception is a 500, logged, with no details sent to the client (unless `debug: true`).

**A controller with a `Result` and its error path:**

```php
use Plumber\{Http\Enum\Method, Http\Responder, Routing\Attribute\Route, Routing\Contract\RouterInterface};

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
            err: fn(UserNotFound $e) => $this->respond->json(['error' => "User {$e->id} not found."], 404),
        );
    }

    #[Route(Method::Post, '/users', name: 'users.store')]
    public function store(ServerRequestInterface $request, RegisterUser $register): ResponseInterface
    {
        return NewUser::fromInput((array) $request->getParsedBody())->andThen($register)->match(
            ok: fn(User $user) => $this->respond->json($user, 201, [
                'location' => $this->router->url('users.show', ['id' => $user->id]),
            ]),
            err: fn(InvalidInput|EmailTaken $e) => match (true) {
                $e instanceof InvalidInput => $this->respond->json(['errors' => $e->errors], 422),
                $e instanceof EmailTaken => $this->respond->json(['error' => 'Already registered.'], 409),
            },
        );
    }
}
```

`GET /users/9` for a missing user answers `404 {"error":"User 9 not found."}`; `GET /users/abc` fails `\d+` and
answers `404 {"error":"Not Found"}`; `DELETE /users/1` answers `405` with an `Allow` header.

**Reading the query string and validating it:**

```php
use Plumber\Http\Exception\HttpException;

$app->get('/users', static function (ServerRequestInterface $request): array {
    $query = $request->getQueryParams();
    $limit = filter_var($query['limit'] ?? 20, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);

    if ($limit === false) {
        throw new HttpException(422, 'limit must be an integer from 1 to 100.');
    }

    return ['limit' => $limit, 'after' => (int) ($query['after'] ?? 0)];
});
```

`GET /users?limit=5&after=10` answers `200 {"limit":5,"after":10}`; `?limit=500` answers
`422 {"error":"limit must be an integer from 1 to 100."}`.

## Middleware

Plain PSR-15. It either answers itself (a **short-circuit**) or calls `$handler->handle()` and may change the
response. Per-request data goes on the request with `withAttribute()`:

```php
use Plumber\Http\Exception\HttpException;
use Psr\Http\Server\MiddlewareInterface;

final readonly class RequireApiKey implements MiddlewareInterface
{
    public function __construct(#[\SensitiveParameter] private string $apiKey) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // An empty key (API_KEY unset) refuses every request: it must not accept one that sends no header.
        if ($this->apiKey === '' || !hash_equals($this->apiKey, $request->getHeaderLine('x-api-key'))) {
            throw new HttpException(401, 'Missing or wrong API key.'); // short-circuit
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

`GET /admin/stats` answers `401 {"error":"Missing or wrong API key."}` without the header, `200` with it. Global
middleware (`$app->middleware(…)`) wraps every route; group and route middleware wrap only theirs.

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

Swap a service for the test with `$app->container->set(…)` before the first request: the latest registration
of an id wins.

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

Testing a runtime, a worker loop or a service double: [references/testing.md](references/testing.md).

## Worker mode

Code must be safe when the app boots once and serves many requests: long-lived objects keep no
per-request state. With `plumberphp/frankenphp` installed, the `plumber-frankenphp` skill has the rules.

## Review checklist

- [ ] Concrete classes are named only in bootstrap.php; other classes depend on interfaces.
- [ ] Each class gets services through its constructor or handler parameters, not from a stored
      container or `App`.
- [ ] Configuration (keys, DSNs, limits) reaches a class through a `set()` factory reading the
      environment, not through `getenv()` inside the class.
- [ ] Expected failures are `Result` errors mapped to statuses in the controller; `HttpException` only
      for an answer the client should see; nothing returns an internal exception message.
- [ ] Route placeholders are constrained where the type allows (`{id:\d+}`), and more specific routes
      are registered before the catch-alls they overlap.
- [ ] Long-lived objects keep no per-request state.
- [ ] `mago analyze`, `mago lint` and the tests pass.

## Gotchas

- **First match wins**: register `/users/me` before `/users/{id}`.
- **A class-typed parameter with a default is still autowired**: `DateTimeZone $tz = new
  DateTimeZone('UTC')` makes the container try to build a `DateTimeZone` and fail. Bind such a class
  with a factory.
- **A nullable interface parameter without a default needs a binding**: `?FooInterface $foo` is an error
  when unbound (a concrete class is autowired); write `?FooInterface $foo = null`.
- **Configuration can't be autowired**: a class taking a `string $apiKey` needs a `set()` factory.
- **JSON bodies need `JsonBodyParser`**: `$request->getParsedBody()` is `null` for an `application/json`
  request until bootstrap.php registers `$app->middleware(JsonBodyParser::class)`. Without it the endpoint
  above reads an empty array.
- **Group and route middleware never see a 404 or 405**: they run after routing matched. Register middleware
  that must see every request (a request id, access log) with `$app->middleware()`.
- **Middleware order**: `$app->middleware(A::class, B::class)` runs A outside B. Error handling wraps
  global middleware; routing runs after it.
- **Error responses skip global middleware**: a 404, an `HttpException` or a 500 unwinds past
  `$app->middleware()` layers, so their headers are missing. Headers every response needs (CORS, a request id)
  go in `$app->outerMiddleware()`, which runs outside error handling; it must not throw.
- **Route parameters arrive percent-decoded and client-controlled**: any parameter, not only a catch-all, can
  hold `/`, `..` and NUL (`%2F`, `%2e%2e`, `%00`). Before using one as a file path, resolve it with `realpath()`
  and check the base directory prefix, or constrain it: `{id:[A-Za-z0-9_-]+}`.
- **Write a route path the way a request carries it**: literals percent-encoded (`/caf%C3%A9`, not `/café`),
  parameter names starting with a letter or an underscore. A literal with a space, non-ASCII, a stray `%`, or a
  `{` / `}` outside a placeholder throws `InvalidArgumentException` at registration, as does a broken
  constraint.
- **`#[Route]` is `Plumber\Routing\Attribute\Route`**, not `Plumber\Routing\Route` (the registered route): with
  the wrong import `controllers()` throws `LogicException`, and a controller with no `#[Route]` method too.
- **`GET` routes answer `HEAD`**; a known path with another method answers 405 with `Allow`.

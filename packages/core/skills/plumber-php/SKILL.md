---
name: plumber-php
description: Builds JSON APIs with the plumberphp/core micro-framework (PHP 8.5, PSR-7/11/14/15/17). Use when writing or reviewing a Plumber PHP app's bootstrap.php, routes, controllers, handlers, middleware, container bindings, extensions or entry scripts; or when adding a dependency to a class. Each installed plumberphp/* package ships its own skill (plumberphp/events, plumberphp/database, plumberphp/frankenphp, plumberphp/mcp).
metadata:
  author: Nandor Dudas
  version: '2026.12.08'
---

# plumber-php

A Plumber PHP app is a **composition root** plus small classes that ask for what they need:

- `bootstrap.php` is the only file that names concrete classes. It creates the `Container` and the `App`,
  binds interfaces, registers middleware (`JsonBodyParser` for JSON bodies), routes and listeners, and
  returns `$app`.
- Everything else (controllers, use cases, middleware, listeners, repositories) declares its dependencies
  as **constructor parameters** typed with interfaces. The container builds it.
- Entry scripts only pick a runtime: `public/index.php` runs `new SapiRuntime()->run(require
  dirname(__DIR__) . '/bootstrap.php')`, a FrankenPHP `worker.php` runs `FrankenPhpWorkerRuntime`.

Read the references when the task needs them:

- [references/api.md](references/api.md): App, routing syntax, handler arguments and return values,
  Responder, HttpException, middleware, container, extensions, runtimes. Read it before using an API you
  haven't used in this session.
- Packages: the `plumber-events`, `plumber-database`, `plumber-frankenphp` and `plumber-mcp` skills, shipped in
  each package's `skills/` folder.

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
3. **Optional dependency**: `?Foo $foo = null` gets the binding if there is one, else `null`.

Done when: the class reads its dependencies from properties set by its constructor, and every
interface it asks for is bound in bootstrap.php.

The container stays in bootstrap.php. There is no `Container::getInstance()`; a class that stores the
container or the `App` and pulls services out of it hides its dependencies and makes tests build the
whole app. Inject `ContainerInterface` only into code whose job is turning class names into objects (a
plugin loader, a dispatcher), as core's `LazyMiddleware` does. Tests use `$app->container` from
outside.

## Writing an endpoint

1. **Route it.** Attribute routes on a controller method, registered with `$app->controllers(…)`, or
   `$app->get('/path', $handler)` in bootstrap.php. Constrain placeholders: `{id:\d+}`.
2. **Take arguments by name and type.** Route parameters by name, cast to the declared type
   (`int $id`; a value that doesn't fit is a 404). The request as `ServerRequestInterface`. Any service
   the container has, per call.
3. **Return the response.** An array or `JsonSerializable` becomes 200 JSON, a string 200 text, `null`
   204, a `ResponseInterface` passes through. A `Result` is refused (a 500, logged): map it with `->match()`.
   Use `Responder` for another status or headers.
4. **Answer expected failures.** Domain code returns `Result` (nandordudas/result-php) with typed
   errors; the controller turns each error type into a status with `->match()` and a `match (true)`
   over the error classes. `throw new HttpException(404, '…')` works from anywhere in the pipeline.
   Any other exception is a 500, logged, with no details sent to the client (unless `debug: true`).

```php
use Plumber\Http\Enum\Method;
use Plumber\Routing\Attribute\Route;

#[Route(Method::Post, '/users', name: 'users.store')]
public function store(ServerRequestInterface $request, RegisterUser $register): ResponseInterface
{
    return $register((array) $request->getParsedBody())->match(
        ok: fn(User $user) => $this->respond->json($user, 201, [
            'location' => $this->router->url('users.show', ['id' => $user->id]),
        ]),
        err: fn(InvalidInput|EmailTaken $e) => match (true) {
            $e instanceof InvalidInput => $this->respond->json(['errors' => $e->errors], 422),
            $e instanceof EmailTaken => $this->respond->json(['error' => 'Already registered.'], 409),
        },
    );
}
```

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
- **Middleware order**: `$app->middleware(A::class, B::class)` runs A outside B. Error handling wraps
  everything; routing runs after global middleware.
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

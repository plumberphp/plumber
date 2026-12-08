---
name: plumber-php
description: Builds JSON APIs with the nandordudas/plumber-php micro-framework (PHP 8.5, PSR-7/11/14/15/17) and its packages plumber-database and plumber-frankenphp. Use when writing or reviewing a plumber-php app's bootstrap.php, routes, controllers, handlers, middleware, container bindings, events, database repositories or entry scripts; when adding a dependency to a class; or when code must be safe in FrankenPHP worker mode.
metadata:
  author: Nandor Dudas
  version: '2026.12.08'
---

# plumber-php

A plumber-php app is a **composition root** plus small classes that ask for what they need:

- `bootstrap.php` is the only file that names concrete classes. It creates the `Container` and the `App`,
  binds interfaces, registers middleware, routes and listeners, and returns `$app`.
- Everything else (controllers, use cases, middleware, listeners, repositories) declares its dependencies
  as **constructor parameters** typed with interfaces. The container builds it.
- Entry scripts only pick a runtime: `public/index.php` runs `new SapiRuntime()->run(require
  'bootstrap.php')`, a FrankenPHP `worker.php` runs `FrankenPhpWorkerRuntime`.

Read the references when the task needs them:

- [references/api.md](references/api.md): App, routing syntax, handler arguments and return values,
  Responder, HttpException, middleware, container, events, runtimes. Read it before using an API you
  haven't used in this session.
- [references/database.md](references/database.md): plumber-database drivers, queries, transactions,
  errors and worker reconnects. Read it before writing a repository or SQL.

## Ask the running app

When the `plumber` MCP server (package `nandordudas/plumber-mcp`) is connected, its answers come from the
app itself, so prefer them over reading source:

- `list_routes` before adding or changing a route: the existing paths, names and matching order.
- `match_route` to see which handler a request reaches, or why it is a 404 or 405.
- `resolve_service` when the container can't build a class: it returns the container's own error.
- `send_request` to try an endpoint after a change. It runs the real app; writes are real.

The server loads the app once: after changing bootstrap.php or a route, ask the user to reconnect it
(`/mcp` in Claude Code) before trusting its answers.

## Adding a dependency to a class

1. **Add a constructor parameter** typed with the narrowest interface that does the job:
   `RouterInterface` for URLs, `EventDispatcherInterface` for events, `Responder` for responses,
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
plugin loader, a dispatcher), as core's `ListenerProvider` does. Tests use `$app->container` from
outside.

## Writing an endpoint

1. **Route it.** Attribute routes on a controller method, registered with `$app->controllers(…)`, or
   `$app->get('/path', $handler)` in bootstrap.php. Constrain placeholders: `{id:\d+}`.
2. **Take arguments by name and type.** Route parameters by name, cast to the declared type
   (`int $id`; a value that doesn't fit is a 404). The request as `ServerRequestInterface`. Any service
   the container has, per call.
3. **Return the response.** An array or `JsonSerializable` becomes 200 JSON, a string 200 text, `null`
   204, a `ResponseInterface` passes through. Use `Responder` for another status or headers.
4. **Answer expected failures.** Domain code returns `Result` (nandordudas/result-php) with typed
   errors; the controller turns each error type into a status with `->match()` and a `match (true)`
   over the error classes. `throw new HttpException(404, '…')` works from anywhere in the pipeline.
   Any other exception is a 500, logged, with no details sent to the client.

```php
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

With `FrankenPhpWorkerRuntime` the app boots once and serves many requests, so every object built
once is **long-lived**:

- `set()` services, middleware instances and the router live across requests. Per-request state (the
  current user, a request id) goes on the request: `$request->withAttribute(…)` in middleware, read in
  the handler.
- Properties of long-lived objects hold configuration and collaborators, never request data.
- Static properties and caches grow for the worker's lifetime: bound them by keys from code.
- Database connections persist; plumber-database reconnects after a lost connection (see the database
  reference).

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
- **A nullable class parameter without a default needs a binding**: `?Foo $foo` is an error when unbound;
  write `?Foo $foo = null`.
- **Configuration can't be autowired**: a class taking a `string $apiKey` needs a `set()` factory.
- **Middleware order**: `$app->middleware(A::class, B::class)` runs A outside B. Error handling wraps
  everything; routing runs after global middleware.
- **Route parameters arrive percent-decoded**: validate before using one as a path.
- **`GET` routes answer `HEAD`**; a known path with another method answers 405 with `Allow`.

# API

Core namespace `NandorDudas\Plumber`. PHP ≥ 8.5. Full guide: https://nandordudas.github.io/plumber-php/

## App

`new App(Container $container = new Container(), bool $debug = false, Router $router = new Router())`

| Method | Does |
| --- | --- |
| `middleware(MiddlewareInterface\|Closure\|string ...$m): static` | global middleware, outermost first |
| `get / post / put / patch / delete / any(string $path, $handler): Route` | one route |
| `map(Method\|list<Method> $methods, string $path, $handler): Route` | a chosen set of methods |
| `group(string $prefix, Closure(Router): void $routes, array $middleware = []): void` | shared prefix and middleware; nests |
| `controllers(string ...$classes): void` | registers `#[Route]` methods |
| `listen(string $event, callable\|string\|array $listener): static` | PSR-14 listener |
| `handle(ServerRequestInterface): ResponseInterface` | PSR-15; tests call it directly |
| `public readonly Container $container`, `Router $router` | for bootstrap.php and tests |

`debug: true` adds the exception's class, message, file, line and trace to 500 bodies. Development only.

The constructor binds `App`, `Router`, `RouterInterface`, and registers `LoggerInterface` (`ErrorLogger`,
to `error_log`), the six PSR-17 factory interfaces, `ListenerProviderInterface` and
`EventDispatcherInterface`, each only if the id isn't registered yet. Replace any of them with
`$container->set()` before the first request.

## Routes

A handler is a closure, `[Controller::class, 'method']`, or an invokable class name. Classes come from the
container when the route is hit.

| Path | Matches |
| --- | --- |
| `/users/{id}` | one segment |
| `/users/{id:\d+}` | a constrained segment |
| `/posts/{slug?}` | optional: `/posts` and `/posts/hello` |
| `/archive/{year?:\d{4}}` | optional and constrained |
| `/files/{path:.+}` | catch-all spanning slashes |
| `/report.{format}` | placeholder inside a segment |

- First registered match wins. `GET` also answers `HEAD`. Known path, other method: 405 with `Allow`.
  Unknown path: 404. Method outside GET HEAD POST PUT PATCH DELETE OPTIONS: 501.
- `Route::name('users.show')`, `Route::middleware(...)` chain on a registered route.
- `RouterInterface::url('users.show', ['id' => 42])` → `/users/42`; unknown keys become the query string.
- Attribute: `#[Route(Method|list<Method> $methods, string $path, ?string $name = null, array $middleware = [])]`
  from `NandorDudas\Plumber\Routing\Attribute\Route`, `Method` from `NandorDudas\Plumber\Http\Enum\Method`.

## Handler arguments

Per parameter, first that applies:

1. the request, for `ServerRequestInterface` (or the concrete class);
2. the route parameter of that name, cast to the declared type: `int`, `float`, `bool` from canonical
   spellings only (`42`, not `042` or `+42`), a backed enum via `tryFrom()`, a union to its narrowest
   fitting member. A value that doesn't fit is a 404;
3. a service from the container, for a class or interface type;
4. the default value, then `null` for a nullable type.

Anything else throws (a configuration error, 500).

## Return values

| Return | Response |
| --- | --- |
| `ResponseInterface` | as is |
| array, `JsonSerializable` | 200 JSON |
| string, `Stringable` | 200 `text/plain; charset=utf-8` |
| `null` | 204 |

Anything else throws.

`Responder` (`NandorDudas\Plumber\Http\Responder`), injected: `json($data, int $status = 200, array $headers = [])`,
`text(string, int $status = 200, array $headers = [])`, `noContent()`, `redirect(string $location, int $status = 302)`.
JSON keeps slashes and Unicode unescaped and zero fractions, and replaces invalid UTF-8.

## Errors

- `throw new HttpException(int $status, string $message = '', array $headers = [], ?Throwable $previous = null)`
  (`NandorDudas\Plumber\Http\Exception\HttpException`): body `{"error": message}` (the reason phrase when
  empty), that status and headers. Not logged unless it wraps a cause.
- Any other exception: 500 `{"error": "Internal Server Error"}`, logged with trace and causes.
- A failure outside the pipeline (container misconfigured, emitter): the runtime logs it and answers a bare
  500; a worker keeps serving.

## Middleware

Plain PSR-15. Register as an instance, a class name (built from the container when a request first
reaches it), or a closure `fn(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface`.

Order: `ErrorMiddleware` (always outermost) → global middleware in registration order → routing →
group middleware → route middleware → handler.

`JsonBodyParser(int $maxBytes = 1 MiB, int $maxDepth = 64)`, opt-in: decodes `application/json` and
`+json` bodies into the parsed body. Too large: 413. Malformed, too deep, or not an object/array: 400.

## Container

`NandorDudas\Plumber\Container\Container`, PSR-11.

| Method | Meaning |
| --- | --- |
| `set(string $id, Closure(Container): mixed $factory)` | shared: built once, on first `get()` |
| `factory(string $id, Closure(Container): mixed $factory)` | built on every `get()` |
| `instance(string $id, mixed $value)` | a ready value |
| `has(string $id): bool` | registered, or an instantiable class |
| `get(string $id): mixed` | lookup; unregistered concrete classes are autowired fresh each time |
| `make(Foo::class): Foo` | `get()` with a type check, for static analysis |

The latest registration of an id wins and drops a value already built for it.

Autowiring, per constructor parameter: a class or interface the container has (bound, or itself
autowirable) → `get()` it; else the default value; else `null` for a nullable builtin; else
`ContainerException`. Unbound interface or unknown id: `NotFoundException`. Abstract class or enum:
`ContainerException` asking for a binding. Cycles: `ContainerException` naming the chain.

## Events

PSR-14, synchronous. `$app->listen(Event::class, $listener)`; dispatch through an injected
`EventDispatcherInterface`.

- A listener is a closure, any callable, an invokable class name, or `[Class::class, 'method']`. Class
  listeners come from the container on every dispatch.
- Registered for a class: hears that class and its subclasses. For an interface: every event implementing it.
- Listeners run in registration order. `StoppableEventInterface` is asked before every listener.

## Runtimes

| Runtime | Package | Entry script |
| --- | --- | --- |
| `Runtime\SapiRuntime` | core | `new SapiRuntime()->run(require __DIR__ . '/../bootstrap.php');` |
| `FrankenPhp\FrankenPhpWorkerRuntime(int $maxRequests = 0)` | `nandordudas/plumber-frankenphp` | `new FrankenPhpWorkerRuntime(maxRequests: 10_000)->run(require __DIR__ . '/bootstrap.php');` |

`maxRequests` restarts the worker after that many requests; 0 runs until FrankenPHP stops it. Your own
runtime implements `Runtime\Contract\RuntimeInterface::run(RequestHandlerInterface $handler): void` and
wraps each request in `Runtime\LastResort::serve(Closure)`.

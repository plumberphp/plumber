# API

Core namespace `Plumber`. PHP ≥ 8.5. Full guide: https://plumberphp.dev/

## App

`new App(Container $container = new Container(), bool $debug = false, Router $router = new Router())`

| Method | Does |
| --- | --- |
| `middleware(MiddlewareInterface\|Closure\|string ...$m): static` | global middleware, outermost first |
| `get / post / put / patch / delete / any(string $path, $handler): Route` | one route |
| `map(Method\|list<Method> $methods, string $path, $handler): Route` | a chosen set of methods |
| `group(string $prefix, Closure(Router): void $routes, array $middleware = []): void` | shared prefix and middleware; nests |
| `controllers(string ...$classes): void` | registers `#[Route]` methods; `LogicException` for a class with none |
| `extend(ExtensionInterface ...$extensions): static` | plugs packages in (`plumberphp/events`, …): each registers its services |
| `handle(ServerRequestInterface): ResponseInterface` | PSR-15; tests call it directly |
| `public readonly Container $container`, `Router $router` | for bootstrap.php and tests |

`debug: true` adds the exception's class, message, file, line and trace to every error response (4xx as well as 5xx).
Development only.

The constructor always binds `App`, `Router` and `RouterInterface` to itself and its router. It also
registers `LoggerInterface` (`ErrorLogger`, to `error_log`) and the six PSR-17 factory interfaces, each only
if the id isn't registered yet: bind your own before creating the `App`, or replace it with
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
- Matching runs on the percent-encoded path, so write literals encoded (`/caf%C3%A9`). Registration throws
  `InvalidArgumentException` for a literal with a space, non-ASCII or a stray `%`, a `{` or `}` outside a
  placeholder, a parameter name that is not `[A-Za-z_][A-Za-z0-9_]*`, a duplicate parameter, or a broken
  constraint (the message carries PCRE's reason).
- Parameter values arrive percent-decoded, and any of them can hold `/`, `..` and NUL (`%2F`, `%2e%2e`,
  `%00`), a default `{id}` included. Constrain (`{id:[A-Za-z0-9_-]+}`) or validate before a file path.
- `Route::name('users.show')`, `Route::middleware(...)` chain on a registered route.
- `RouterInterface::url('users.show', ['id' => 42])` → `/users/42`; unknown keys become the query string.
  A value that is a dot segment (`.`, `..`) is written `%2E` / `%2E%2E`, so the URL keeps it as a value, and
  a value starting with `/` at the very start of the path (`/{path:.+}`) has that slash written `%2F`, so
  the URL never starts with `//`. An empty value for an optional placeholder leaves it out, like a missing
  one; a required one throws `InvalidArgumentException`. Pass adjacent optional parameters left to right:
  `/d/{x?}/{y?}` given only `y` is `/d/q`, which routes `q` to `x`.
- Attribute: `#[Route(Method|list<Method> $methods, string $path, ?string $name = null, array $middleware = [])]`
  from `Plumber\Routing\Attribute\Route`, `Method` from `Plumber\Http\Enum\Method`.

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

Anything else throws, a `Result` too: map it with `->match(ok: …, err: …)` into a `ResponseInterface` first.

`Responder` (`Plumber\Http\Responder`), injected: `json($data, int $status = 200, array $headers = [])`,
`text(string, int $status = 200, array $headers = [])`, `noContent()`, `redirect(string $location, int $status = 302)`.
JSON keeps slashes and Unicode unescaped and zero fractions, and replaces invalid UTF-8.

## Errors

- `throw new HttpException(int $status, string $message = '', array $headers = [], ?Throwable $previous = null)`
  (`Plumber\Http\Exception\HttpException`): body `{"error": message}` (the reason phrase when
  empty), that status and headers. Not logged unless it wraps a cause.
- Any other exception: 500 `{"error": "Internal Server Error"}`, logged with trace and causes.
- A failure outside the pipeline (container misconfigured, emitter): the runtime logs it and answers a bare
  500; a worker keeps serving.

## Middleware

Plain PSR-15. Register as an instance, a class name (built from the container when a request first
reaches it), or a closure `fn(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface`.

Order: `ErrorMiddleware` (always outermost) → global middleware in registration order → routing →
group middleware → route middleware → handler.

Routing stores the match as a request attribute, so group and route middleware (global middleware runs before
routing and sees `null`) read the route and its parameters, for example to authorize on `{id}`:
`$request->getAttribute(RouteMatch::class)?->params['id']`, `RouteMatch` from
`Plumber\Routing\ValueObject\RouteMatch`; `->route` is the matched `Route`.

`JsonBodyParser(int $maxBytes = 1 MiB, int $maxDepth = 64)`, opt-in: decodes `application/json` and
`+json` bodies into the parsed body; without it `getParsedBody()` is `null` for a JSON request. Too large: 413.
Malformed, too deep, or not an object/array: 400.

## Container

`Plumber\Container\Container`, PSR-11.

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

In `plumberphp/events` (`$app->extend($events = new Events())`, then `$events->listen(...)`): see the
`plumber-events` skill.

## Runtimes

| Runtime | Package | Entry script |
| --- | --- | --- |
| `Runtime\SapiRuntime` | core | `new SapiRuntime()->run(require __DIR__ . '/../bootstrap.php');` |
| `FrankenPhp\FrankenPhpWorkerRuntime(int $maxRequests = 0)` | `plumberphp/frankenphp` | `new FrankenPhpWorkerRuntime(maxRequests: 10_000)->run(require __DIR__ . '/bootstrap.php');` |

`maxRequests` restarts the worker after that many requests; 0 runs until FrankenPHP stops it, a negative number
throws `InvalidArgumentException`. Your own
runtime implements `Runtime\Contract\RuntimeInterface::run(RequestHandlerInterface $handler): void` and
wraps each request in `Runtime\LastResort::serve(Closure)`.

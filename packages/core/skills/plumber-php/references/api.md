# API

Core namespace `Plumber`. PHP ≥ 8.5. Full guide: https://plumberphp.dev/

## App

`new App(Container $container = new Container(), bool $debug = false, Router $router = new Router())`

| Method | Does |
| --- | --- |
| `middleware(MiddlewareInterface\|Closure\|string ...$m): static` | global middleware, outermost first |
| `handlePhpErrors(): static` | once at boot, after binding the logger: a PHP warning/notice becomes an `ErrorException` (a logged 500), a deprecation a `warning` log line, an uncaught exception or fatal error a `critical` one |
| `outerMiddleware(MiddlewareInterface\|Closure\|string ...$m): static` | runs outside `ErrorMiddleware`: its headers reach error responses too; must not throw |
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
container when the route is hit, so one that is not bound with `set()` is built again for every request.

```php
$app->get('/ping', static fn(): string => 'pong');       // closure
$app->get('/ping', Ping::class);                          // invokable class: __invoke()
$app->get('/pages/{slug}', [PageController::class, 'show']);
$app->map([Method::Get, Method::Post], '/things', $handler); // a chosen set of methods
$app->group('/api', static function (Router $api): void {
    $api->get('/ping', $handler);                         // GET /api/ping
    $api->group('/v1', static function (Router $v1): void {
        $v1->get('/things', $handler);                    // GET /api/v1/things
    });
}, middleware: [RequestId::class]);
```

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
2. the route parameter of that name, cast to the declared type: `int` and `float` from canonical spellings
   only (`42`, not `042` or `+42`), `bool` from `true`, `false`, `1`, `0`, a backed enum via `tryFrom()`, a
   union to its narrowest fitting member. A value that doesn't fit is a 404;
3. a service from the container, for a class or interface type;
4. the default value, then `null` for a nullable type.

Anything else throws (a configuration error, 500).

```php
enum Color: string { case Red = 'red'; case Blue = 'blue'; }

$app->get('/n/{n}', static fn(int $n): array => ['n' => $n]);
$app->get('/c/{color}', static fn(Color $color): array => ['c' => $color]);
$app->get('/posts/{slug?}', static fn(?string $slug = null): array => ['slug' => $slug]);
```

| Request | Answer |
| --- | --- |
| `GET /n/42` | `200 {"n":42}` |
| `GET /n/042`, `/n/+42`, `/n/abc` | `404`: not a canonical int |
| `GET /c/red` | `200 {"c":"red"}` |
| `GET /c/green` | `404`: `Color::tryFrom('green')` is `null` |
| `GET /posts`, `/posts/hello` | `{"slug":null}`, `{"slug":"hello"}` |

A parameter that matches no route parameter, no container class and has no default, such as
`fn(string $name)` on `/h/{id}`, throws at the request: a 500 whose log line says which one.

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

```php
$respond->json(['a' => 1.0, 'u' => 'é/x'], 201, ['Location' => '/x']); // 201 {"a":1.0,"u":"é/x"}
$respond->redirect('/api/ping', 301);                                  // 301, Location: /api/ping
$respond->text('gone', 410);                                           // 410 gone
```

## Errors

- `throw new HttpException(int $status, string $message = '', array $headers = [], ?Throwable $previous = null)`
  (`Plumber\Http\Exception\HttpException`): body `{"error": message}` (the reason phrase when
  empty), that status and headers. Logged only when its status is 500 or more and it wraps a cause.
- Any other exception: 500 `{"error": "Internal Server Error"}`, logged with trace and causes.
- `debug: true` adds `exception` (class, message, file, line, trace) to that body, for 4xx too.
- A PHP warning or notice is not an exception: call `$app->handlePhpErrors()` at boot to route it, deprecations
  and fatals through the PSR-3 logger (`/guide/error-handling`).
- A failure outside the pipeline (container misconfigured, emitter): the runtime logs it and answers a bare
  500; a worker keeps serving.

## Middleware

Plain PSR-15. Register as an instance, a class name (built from the container when a request first
reaches it), or a closure `fn(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface`.

```php
$app->middleware(static fn(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface
    => $next->handle($request)->withHeader('X-Powered-By', 'plumber'));
```

Order: outer middleware (`outerMiddleware()`) → `ErrorMiddleware` → global middleware in registration order →
routing → group middleware → route middleware → handler.

Routing stores the match as a request attribute, so group and route middleware (global middleware runs before
routing and sees `null`) read the route and its parameters, for example to authorize on `{id}`:
`$request->getAttribute(RouteMatch::class)?->params['id']`, `RouteMatch` from
`Plumber\Routing\ValueObject\RouteMatch`; `->route` is the matched `Route`.

A request that matches no route (404) or no method (405) never reaches group or route middleware. Put
middleware that must see every request, such as a request id, in the global list.

`JsonBodyParser(int $maxBytes = 128 KiB, int $maxDepth = 64)`, opt-in: decodes `application/json` and
`+json` bodies into the parsed body; without it `getParsedBody()` is `null` for a JSON request. Too large: 413.
Malformed, too deep, or not an object/array: 400.

## Container

`Plumber\Container\Container`, PSR-11.

| Method | Meaning |
| --- | --- |
| `set(string $id, Closure(Container): mixed $factory)` | shared: built once, on first `get()` |
| `factory(string $id, Closure(Container): mixed $factory)` | built on every `get()` |
| `bind(string $id, string $target)` | `$id` resolves to `$target`, with the target's lifetime: `bind(Iface::class, Impl::class)` |
| `share(string $class)` | an autowired class, built once like `set()` |
| `instance(string $id, mixed $value)` | a ready value |
| `fallback(array $instances)` | ready values for the ids that have no binding yet (`App` registers its defaults this way); never reflects, an autowirable class does not count as bound |
| `has(string $id): bool` | registered, or an instantiable class |
| `get(string $id): mixed` | lookup; unregistered concrete classes are autowired fresh each time |
| `make(Foo::class): Foo` | `get()` with a type check, for static analysis |

The latest registration of an id wins and drops a value already built for it.

```php
$container->set(UserRepositoryInterface::class, static fn(): UserRepositoryInterface => new InMemoryUserRepository());
$container->get(UserRepositoryInterface::class) === $container->get(UserRepositoryInterface::class); // true: set() is shared
$container->get(RegisterUser::class); // autowired: its UserRepositoryInterface parameter comes from the binding
```

Autowiring, per constructor parameter: a class or interface the container has (bound, or itself
autowirable) → `get()` it; else the default value; else `null` for a nullable builtin; else
`ContainerException`. Unbound interface or unknown id: `NotFoundException`. Abstract class or enum:
`ContainerException` asking for a binding. Cycles: `ContainerException` naming the chain.

| Constructor parameter | Result |
| --- | --- |
| `UserRepositoryInterface $users`, bound | the bound service |
| `UserRepositoryInterface $users`, unbound | `ContainerException` (`NotFoundException` from `get()` of the interface itself) |
| `?UserRepositoryInterface $users = null`, unbound | `null` |
| `?UserRepositoryInterface $users`, unbound, no default | `ContainerException`: add `= null` |
| `int $port = 8080` | `8080` |
| `string $apiKey` | `ContainerException`: needs a `set()` factory on the class |
| `DateTimeZone $tz = new DateTimeZone('UTC')` | `ContainerException`: a class is built even with a default; bind it |

A `set()` service is already lazy: its factory runs on first `get()`, not at registration, so a registered
service nothing resolves costs nothing. For the rarer case of a service that *is* resolved on a hot path
(injected into a shared handler) but whose construction is expensive and only some requests use it, return a
PHP 8.4 lazy proxy from the factory — the real object is built on first use (the first property read or write, which any method using its state
does), not on `get()`:

```php
$container->set(ReportClient::class, static fn(): ReportClient =>
    new ReflectionClass(ReportClient::class)->newLazyProxy(static fn(): ReportClient => new ReportClient(/* … */)));
```

The proxy is `instanceof ReportClient` and forwards every call. Only reach for it when a profile shows the
construction cost; the `set()`/`get()` laziness above covers the common case. Worker mode: a shared proxy
materializes once and caches on the long-lived instance, so use it only for stateless singletons, never for
per-request state.

## Extensions

`$app->extend(new MyExtension())` calls `register(App $app)` once, at boot, before the first request. An
extension binds services and may add middleware and routes:

```php
use Plumber\{App, Contract\ExtensionInterface};

final readonly class ClockExtension implements ExtensionInterface
{
    public function register(App $app): void
    {
        $app->container->set(ClockInterface::class, static fn(): ClockInterface => new SystemClock());
        $app->middleware(RequestId::class);
        $app->get('/time', static fn(ClockInterface $clock): array => ['now' => $clock->now()->format(DATE_ATOM)]);
    }
}
```

Bind with `has()` first when the app should be able to override the default, as `plumberphp/events` does.

## Events

In `plumberphp/events` (`$app->extend($events = new Events())`, then `$events->listen(...)`): see the
`plumber-events` skill.

## Runtimes

| Runtime | Package | Entry script |
| --- | --- | --- |
| `Runtime\SapiRuntime` | core | `new SapiRuntime()->run(require __DIR__ . '/../bootstrap.php');` |
| `FrankenPhp\FrankenPhpWorkerRuntime(int $maxRequests = 0)` | `plumberphp/frankenphp` | `new FrankenPhpWorkerRuntime(maxRequests: 10_000)->run(require __DIR__ . '/bootstrap.php');` |

`maxRequests` restarts the worker after that many requests; 0 runs until FrankenPHP stops it, a negative number
throws `InvalidArgumentException`.

Your own runtime implements `Runtime\Contract\RuntimeInterface::run(RequestHandlerInterface $handler): void`
and wraps each request in `Runtime\LastResort::serve(Closure)`, so a failure that escapes the app is logged
and answered with a bare 500 (the failed request's headers dropped) instead of ending the process. `SapiEmitter` throws on an unreadable body before sending any header. Give the runtime the app's logger
(`new SapiRuntime(logger: $logger)`, `new FrankenPhpWorkerRuntime(logger: $logger)`, `LastResort::serve($fn, $logger)`)
and it logs there as `critical`; without one, one `[plumber] …` line goes to `error_log()`.

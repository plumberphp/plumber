# API

Core namespace `Plumber`. PHP ≥ 8.5. Full guide: https://plumberphp.dev/

## App

`new App(Container $container = new Container(), bool $debug = false, Router $router = new Router())`

| Method | Does |
| --- | --- |
| `middleware(MiddlewareInterface\|Closure\|string ...$m): static` | global middleware, outermost first |
| `outerMiddleware(MiddlewareInterface\|Closure\|string ...$m): static` | runs outside `ErrorMiddleware`: its headers reach error responses too; must not throw |
| `get / post / put / patch / delete / any(string $path, $handler): RouteDefinition` | one route |
| `map(Method\|list<Method> $methods, string $path, $handler): RouteDefinition` | a chosen set of methods |
| `group(string $prefix, Closure(Router): void $routes, array $middleware = []): void` | shared prefix and middleware; nests |
| `controllers(string ...$classes): void` | registers `#[Route]` methods; `LogicException` for a class with none |
| `extend(ExtensionInterface ...$extensions): static` | plugs packages in (`plumberphp/events`, …): each registers its services |
| `run(RuntimeInterface $runtime = new SapiRuntime()): void` | the entry script's one call, once per process: installs PHP's error handlers (a warning or notice becomes a logged 500, a deprecation a `warning` line, an uncaught exception or fatal a `critical` one and a bare 500), builds the pipeline, checks the route table, serves with the app's logger |
| `handle(ServerRequestInterface): ResponseInterface` | PSR-15; tests call it directly (no PHP error handlers, no runtime) |
| `public readonly Container $container`, `Router $router` | for bootstrap.php and tests |

`debug: true` adds the exception's class, message, file, line and trace to every error response. Development only.

The constructor binds `App`, `Router` and `RouterInterface` to itself and its router, and registers `LoggerInterface`
(`ErrorLogger`, to `error_log`) and the six PSR-17 factories with `fallback()`: bind your own first, or replace
with `$container->set()` before the first request.

## Routes

A handler is a closure, `[Controller::class, 'method']`, or an invokable class name, taken from the container
when the route is hit (built again per request unless bound with `set()`).

```php
$app->get('/ping', static fn(): string => 'pong');       // closure
$app->get('/ping', Ping::class);                          // invokable class: __invoke()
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
  Unknown path: 404. A method outside GET HEAD POST PUT PATCH DELETE OPTIONS: 501. A route repeating an earlier
  one's method and path pattern (`/users/{id}` and `/users/{uid}` are one; a `HEAD` route behind a `GET`) or its
  name makes `run()` throw `LogicException` at boot (`$app->router->compile()` checks without serving).
- Registration throws `InvalidArgumentException` for a bad literal (see the skill's gotchas), a parameter name
  that is not `[A-Za-z_][A-Za-z0-9_]*`, a duplicate parameter, or a broken constraint (the message carries PCRE's
  reason).
- `RouteDefinition::name('users.show')`, `RouteDefinition::middleware(...)` chain on a registered route.
- `RouterInterface::url('users.show', ['id' => 42])` → `/users/42`; unknown keys become the query string.
  Dot segments (`.`, `..`) are written `%2E`, and a leading `/` of a value at the start of the path `%2F`. An empty
  value for an optional placeholder leaves it out; for a required one it throws `InvalidArgumentException`. Pass
  adjacent optional parameters left to right: `/d/{x?}/{y?}` given only `y` is `/d/q`, which routes `q` to `x`.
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

`/n/42` answers `{"n":42}`; `/n/042`, `/n/+42`, `/n/abc` and `/c/green` (`tryFrom()` gives `null`) answer 404;
`/posts` answers `{"slug":null}`.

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

`Responder` (`Plumber\Http\Responder`), injected: `json($data, Status|int $status = Status::Ok, array $headers = [])`,
`text(string, Status|int $status = Status::Ok, array $headers = [])`, `noContent()`,
`redirect(string $location, Status|int $status = Status::Found)`. `Status` is `Plumber\Http\Enum\Status`; a plain
int works too. JSON keeps slashes and Unicode unescaped and zero fractions, and replaces invalid UTF-8.

```php
$respond->json(['a' => 1.0, 'u' => 'é/x'], Status::Created, ['Location' => '/x']); // 201 {"a":1.0,"u":"é/x"}
```

## Errors

- `throw new HttpException(Status|int $status, string $message = '', array $headers = [], ?Throwable $previous = null)`
  (`Plumber\Http\Exception\HttpException`): body `{"error": message}` (the reason phrase when
  empty), that status and headers; a status outside 400-599 throws `InvalidArgumentException`. Logged only when its
  status is 500 or more and it wraps a cause.
- Any other exception: 500 `{"error": "Internal Server Error"}`, logged with trace and causes.
- `$app->run()` routes PHP warnings, notices, deprecations and fatals through the PSR-3 logger.
- A failure outside the pipeline (container misconfigured, emitter): the runtime logs it and answers a bare 500;
  a worker keeps serving. https://plumberphp.dev/guide/error-handling

## Middleware

Plain PSR-15. Register as an instance, a class name (built from the container when a request first
reaches it), or a closure `fn(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface`
(`$next->handle($request)->withHeader(…)`).


Order: outer middleware (`outerMiddleware()`) → `ErrorMiddleware` → global middleware in registration order →
routing → group middleware → route middleware → handler.

Routing stores the match as a request attribute; group and route middleware (global middleware sees `null`) read
it: `$request->getAttribute(RouteMatch::class)?->params['id']`, `RouteMatch` from
`Plumber\Routing\ValueObject\RouteMatch`; `->route` is the matched `RouteDefinition`.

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
| `fallback(array<string, Closure(Container): mixed> $factories)` | shared factories, like `set()`, for the ids with no binding yet: an extension's defaults (`App` registers its own this way), which an app replaces by binding before `extend()`; never reflects, an autowirable class does not count as bound |
| `has(string $id): bool` | registered, or an instantiable class |
| `get(string $id): mixed` | lookup; unregistered concrete classes are autowired fresh each time |
| `make(Foo::class): Foo` | `get()` with a type check, for static analysis |

The latest registration of an id wins and drops a value already built for it.

```php
$container->set(UserRepositoryInterface::class, static fn(): UserRepositoryInterface => new InMemoryUserRepository());
$container->get(UserRepositoryInterface::class) === $container->get(UserRepositoryInterface::class); // true: set() is shared
$container->get(RegisterUser::class); // autowired: its UserRepositoryInterface parameter comes from the binding
```

Autowiring, per constructor parameter: an instance, then a binding (`set()`, `bind()`, `fallback()`), then the
default value, then an autowirable class, then `null` for a nullable builtin, else `ContainerException`. An unbound
interface or unknown id: `NotFoundException`. An abstract class or enum, or a cycle: `ContainerException`.

| Constructor parameter | Result |
| --- | --- |
| `UserRepositoryInterface $users`, unbound | `ContainerException` |
| `?UserRepositoryInterface $users = null`, unbound | `null` (without `= null`: `ContainerException`) |
| `int $port = 8080` | `8080` |
| `string $apiKey` | `ContainerException`: needs a `set()` factory on the class |

A `set()` service is lazy already: its factory runs on first `get()`. For a service resolved on a hot path whose
construction is costly and used by few requests, return a lazy proxy from the factory (built on first property
access). Only when a profile shows the cost, and only for stateless singletons (worker mode):

```php
$container->set(ReportClient::class, static fn(): ReportClient =>
    new ReflectionClass(ReportClient::class)->newLazyProxy(static fn(): ReportClient => new ReportClient(/* … */)));
```

## Extensions

`$app->extend(new MyExtension())` calls `register(App $app)` once, at boot, before the first request. An
extension binds its services with `fallback()`, so an app replaces one by binding it before `extend()`, and may
add middleware and routes:

```php
use Plumber\{App, Contract\ExtensionInterface};

final readonly class ClockExtension implements ExtensionInterface
{
    public function register(App $app): void
    {
        $app->container->fallback([ClockInterface::class => static fn(): ClockInterface => new SystemClock()]);
        $app->middleware(RequestId::class);
        $app->get('/time', static fn(ClockInterface $clock): array => ['now' => $clock->now()->format(DATE_ATOM)]);
    }
}
```

An extension that should let the app override a default uses `fallback()`, as `plumberphp/events` does. Events:
see the `plumber-events` skill.

## Runtimes

| Runtime | Package | Entry script |
| --- | --- | --- |
| `Runtime\SapiRuntime` | core | `(require __DIR__ . '/../bootstrap.php')->run();` |
| `FrankenPhp\FrankenPhpWorkerRuntime(int $maxRequests = 0)` | `plumberphp/frankenphp` | `(require __DIR__ . '/bootstrap.php')->run(new FrankenPhpWorkerRuntime(maxRequests: 10_000));` |

`maxRequests` restarts the worker after that many requests (0 runs until FrankenPHP stops it; negative throws
`InvalidArgumentException`).

Your own runtime implements `Runtime\Contract\RuntimeInterface::run(RequestHandlerInterface $handler,
?LoggerInterface $logger = null): void` and wraps each request in `Runtime\LastResort::serve(Closure, $logger)`, so a
failure that escapes the app is logged (`critical`) and answered with a bare 500 instead of ending the process.
`$app->run($runtime)` passes the app's logger.

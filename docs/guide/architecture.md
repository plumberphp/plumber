---
description: "The request pipeline, the modules of core, conventions, the defaults the app registers, extensions, and what is built once."
---

# Architecture

`App` is a PSR-15 request handler: it takes a request and returns a response. Everything inside it is
middleware (code that wraps the rest of the pipeline) or the final handler you wrote.

## The request pipeline

Every request runs through:

```
[outer middleware →] ErrorMiddleware → your global middleware → RoutingMiddleware → route middleware → handler
```

| Stage | Does |
|---|---|
| outer middleware | Optional, added with `$app->outerMiddleware(...)`: sees every response, error responses included; must not throw |
| `ErrorMiddleware` | Turns any `Throwable` into a JSON response; logs unexpected ones; in debug mode adds exception details |
| global middleware | Whatever you add with `$app->middleware(...)`, outermost first |
| `RoutingMiddleware` | Matches method and path; 404, 405 with `Allow`, 501 for unknown methods; stores the `RouteMatch` as a request attribute |
| route middleware | Middleware attached to the route or its group |
| handler | Called by `HandlerInvoker` with resolved arguments; its return value becomes a response |

The runtime feeds requests in and emits responses (see [Runtimes](/guide/runtimes)). The app itself never
reads superglobals and never sends output. A `HEAD` request is routed like a `GET`; `App` drops the response
body and keeps its size as `Content-Length`.

<ArchifyDiagram name="request-lifecycle" title="A request through Plumber PHP, in worker mode" :height="560" />

### Where your middleware sits

Global middleware runs before routing, so it cannot see which route matched. Route middleware runs after,
and can read the match from the `RouteMatch` request attribute. A failure, such as the 404 for an unknown
path, is an exception that unwinds the pipeline up to `ErrorMiddleware`, so code after `$next->handle()` in a
global middleware does not run for it.

```php
use Plumber\App;
use Plumber\Routing\ValueObject\RouteMatch;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

$app = new App();

// One middleware, attached twice: it logs the route it can see and tags the response.
$trace = static fn(string $name) => static function (
    ServerRequestInterface $request,
    RequestHandlerInterface $next,
) use ($name) {
    $route = $request->getAttribute(RouteMatch::class)?->route->name ?? 'no route yet';
    error_log("{$name} sees {$route}");

    return $next->handle($request)->withHeader("X-{$name}", 'yes');
};

$app->middleware($trace('Global'));
$app->get('/hello', static fn(): array => ['hello' => 'world'])->name('hello')->middleware($trace('Route'));
```

```
GET /hello    200  X-Route: yes, X-Global: yes
              log: "Global sees no route yet", "Route sees hello"
GET /missing  404  no X-Global header
              log: "Global sees no route yet"
```

For `/missing` the route middleware never ran, and the 404 response was built by `ErrorMiddleware`, outside the
global middleware, so it carries none of its headers. Headers every response needs, errors included (CORS, a
request id), go in [outer middleware](/guide/middleware#failures-skip-the-way-back).

## Modules

| Namespace | Contents |
|---|---|
| `Http\Message` | PSR-7: `Request`, `ServerRequest`, `Response`, `Stream`, `Uri`, `UploadedFile` |
| `Http\Factory` | `HttpFactory`: all six PSR-17 factories in one class |
| `Http` | `ServerRequestCreator` (builds the request from globals, never throws on client input), `Responder` |
| `Http\Enum` · `Http\ValueObject` · `Http\Exception` | `Method`, `Status` · `Headers` · `HttpException` |
| `Routing` | `Router`, `Route`, `HandlerInvoker`, `Attribute\Route` |
| `Routing\Contract` · `Routing\Error` · `Routing\ValueObject` | `RouterInterface` · `RouteNotFound`, `MethodNotAllowed` · `RouteMatch` |
| `Middleware` | `Pipeline`, `ErrorMiddleware`, `RoutingMiddleware`, `RouteHandler`, `JsonBodyParser`, `CallableMiddleware`, `LazyMiddleware` |
| `Container` | PSR-11 `Container` with autowiring |
| `Runtime` | `SapiRuntime`, `SapiEmitter`, `LastResort` (see [your own runtime](/guide/runtimes#your-own-runtime)) |
| `Log` | `ErrorLogger`, a PSR-3 logger writing through `error_log()` (stderr in Docker) |
| `Contract` | `ExtensionInterface`: how a package plugs into an app (`$app->extend(...)`) |

The other first-party modules are [packages](/guide/packages) of their own: `Plumber\Codegen`
(plumberphp/codegen), `Plumber\Database` (plumberphp/database), `Plumber\Events` (plumberphp/events),
`Plumber\FrankenPhp` (plumberphp/frankenphp) and `Plumber\Mcp` (plumberphp/mcp).

<ArchifyDiagram name="packages" title="Core, the packages, and where yours plug in" :height="640" />

## Conventions

One type per file. Inside each module, types are grouped by role (core has no `Dto\` or `Entity\`; those are for your app, as in the example):

| Sub-namespace | Holds |
|---|---|
| `Contract\` | interfaces (`…Interface`) |
| `Enum\` | enums |
| `ValueObject\` | immutable values compared by content (`Headers`, `RouteMatch`) |
| `Dto\` | validated input carried between layers |
| `Entity\` | objects with identity |
| `Error\` | expected failures returned in `Result::err()`, never thrown |
| `Exception\` | thrown types: defects, infrastructure, HTTP errors |
| `Internal\` | `@internal` helpers, not part of the public API |

**Expected failures are values, defects are exceptions.** A missing row, a taken email or a route that
doesn't match comes back as an `Err` from [result-php](https://plumberphp.github.io/result-php/); a
broken invariant, an unreachable database or a bug throws. [Getting started](/guide/getting-started#services-and-expected-failures)
shows a handler that maps each outcome of a `Result` to a response.

## Defaults the app registers

`new App($container)` binds `App`, `Router` and `RouterInterface` (always its own router), and registers
these unless you bound them first:

- `Psr\Log\LoggerInterface` → `ErrorLogger`
- the six PSR-17 factory interfaces → one shared `HttpFactory`

`Responder` is autowired from those. The pipeline is built on the first request, so binding a different
logger or PSR-17 factory any time before then changes what the whole pipeline uses:

```php
use Plumber\App;
use Plumber\Log\ErrorLogger;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

$app = new App();

// Prefix every log line; ErrorLogger still fills the placeholders and escapes control characters.
$app->container->instance(LoggerInterface::class, new class(new ErrorLogger()) extends AbstractLogger {
    public function __construct(
        private readonly LoggerInterface $inner,
    ) {}

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->inner->log($level, "[my-api] {$message}", $context);
    }
});

$app->get('/boom', static fn() => throw new RuntimeException('oops'));
```

`GET /boom` answers 500 `{"error":"Internal Server Error"}` and the log gets `[error] [my-api] GET /boom failed: oops`,
then the exception and its trace. `ErrorMiddleware` logs the template `{method} {path} failed: {message}` and puts
the values in `$context`, with the exception as `exception`. A logger that prints the request path itself must
escape it, which is why this one wraps `ErrorLogger`.

## Extensions

A package plugs into an app through `ExtensionInterface`: one `register(App $app)` method that binds
services and may add middleware or routes. `$app->extend(...)` calls it once, in order. [Events](/events/)
binds the PSR-14 dispatcher and listener provider this way. A small one of your own:

```php
use Plumber\App;
use Plumber\Contract\ExtensionInterface;

final readonly class Health implements ExtensionInterface
{
    public function __construct(private string $version) {}

    #[\Override]
    public function register(App $app): void
    {
        $app->get('/health', fn(): array => ['status' => 'ok', 'version' => $this->version]);
    }
}

$app = new App();
$app->extend(new Health('1.2.0'));
```

`GET /health` answers `{"status":"ok","version":"1.2.0"}`.

## Built once

The compiled route tables, the pipeline and the container's `set()` services are built on first use, then
reused for as long as the process lives. A worker ([Runtimes](/guide/runtimes)) lives for thousands of
requests, so routes, middleware, bindings and `extend()` calls belong in the boot file, never in a handler or
middleware. A middleware that calls `$app->get()` adds a route on every request: in a worker the route list
grows until the worker restarts, and each new route rebuilds the compiled tables. Under `SapiRuntime` nothing
shows, because the next request boots a fresh app. For state kept in a shared service, see
[a worker-mode pitfall](/guide/getting-started#a-worker-mode-pitfall).

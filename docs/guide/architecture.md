---
description: "How a request travels through Plumber PHP's pipeline, what each core module holds, and how to write a runtime for another server."
---

# Architecture

`App` is a PSR-15 request handler: a request in, a response out. A runtime builds the request and sends the
response, so the app never reads superglobals or prints.

## The request pipeline

```
[outer middleware →] ErrorMiddleware → your global middleware → RoutingMiddleware → route middleware → handler
```

| Stage | Does |
|---|---|
| outer middleware | Optional (`$app->outerMiddleware(...)`): sees every response, error responses included; must not throw |
| `ErrorMiddleware` | Turns any `Throwable` into a JSON response; logs unexpected ones; in debug mode adds details |
| global middleware | What you add with `$app->middleware(...)`, outermost first |
| `RoutingMiddleware` | Matches method and path: 404, 405 with `Allow`, 501 for unknown methods; stores the `RouteMatch` as a request attribute |
| route middleware | Attached to the route or its group |
| handler | Called with resolved arguments; its return value becomes a response |

<ArchifyDiagram name="request-lifecycle" title="A request through Plumber PHP, in worker mode" :height="560" />

Global middleware runs before routing, so it can't see which route matched; route middleware can read the
`RouteMatch` attribute. A failure, such as the 404 for an unknown path, unwinds up to `ErrorMiddleware`, so the
error response carries none of a global middleware's headers. Headers every response needs go in
[outer middleware](/guide/middleware).

## Modules

| Namespace | Holds |
|---|---|
| `Http\Message` | PSR-7: `Request`, `ServerRequest`, `Response`, `Stream`, `Uri`, `UploadedFile` |
| `Http` | `ServerRequestCreator`, `Responder`, `Factory\HttpFactory` (all six PSR-17 factories), `Enum\Method`, `Exception\HttpException` |
| `Routing` | `Router`, `RouteDefinition`, `Attribute\Route`, `Contract\RouterInterface`, `ValueObject\RouteMatch` |
| `Middleware` | `JsonBodyParser`; the pipeline stages above are `Internal\` |
| `Container` | PSR-11 `Container` with autowiring |
| `Runtime` | `SapiRuntime`, `SapiEmitter`, `LastResort`, `Contract\RuntimeInterface` |
| `Log` | `ErrorLogger`, a PSR-3 logger writing through `error_log()` |
| `Contract` | `ExtensionInterface` and `JobInterface` |

One type per file, grouped by role (`Contract\`, `Enum\`, `ValueObject\`, `Error\`, `Exception\`); `Internal\` is not
public API. `new App()` binds an `ErrorLogger` and one `HttpFactory` unless you bound them first. The other
modules are [packages](/guide/packages).

## Writing a runtime

A runtime implements `RuntimeInterface`: `run(RequestHandlerInterface $handler, ?LoggerInterface $logger = null):
void`. `$app->run(new LoopRuntime())` passes the app's logger. Core's building blocks are public:
`ServerRequestCreator::fromGlobals()` builds the request, `SapiEmitter` sends the response through the SAPI, and
`LastResort::serve(Closure, ?LoggerInterface)` runs one request and answers a bare 500 for whatever escapes the app.

```php
use Plumber\{Http\ServerRequestCreator, Runtime\Contract\RuntimeInterface, Runtime\LastResort, Runtime\SapiEmitter};
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Psr\Log\LoggerInterface;

final readonly class LoopRuntime implements RuntimeInterface
{
    public function run(Handler $handler, ?LoggerInterface $logger = null): void
    {
        while (next_request()) { // your server's "wait for the next request" call
            LastResort::serve(function () use ($handler): void {
                new SapiEmitter()->emit($handler->handle(new ServerRequestCreator()->fromGlobals()));
            }, $logger);
        }
    }
}
```

Wrap each request, not the loop, or the first failure ends it. `LastResort` answers through `header()`, so it
suits SAPI-based servers; a server that hands you PSR-7 objects needs its own guard.
[`FrankenPhpWorkerRuntime`](https://github.com/plumberphp/plumber/blob/main/packages/frankenphp/src/FrankenPhpWorkerRuntime.php)
is a complete example. To publish a runtime, see [Writing a package](/guide/packages#writing-a-package).

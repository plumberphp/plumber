---
description: "The request pipeline, the modules of core, conventions, and the defaults the app registers."
---

# Architecture

## The request pipeline

`App` implements PSR-15 `RequestHandlerInterface`. Every request runs through:

```
ErrorMiddleware → your global middleware → RoutingMiddleware → route middleware → handler
```

| Stage | Does |
|---|---|
| `ErrorMiddleware` | Turns any `Throwable` into a JSON response; logs unexpected ones; in debug mode adds exception details |
| global middleware | Whatever you add with `$app->middleware(...)`, outermost first |
| `RoutingMiddleware` | Matches method and path; 404, 405 with `Allow`, 501 for unknown methods; stores the `RouteMatch` as a request attribute |
| route middleware | Middleware attached to the route or its group |
| handler | Called by `HandlerInvoker` with resolved arguments; its return value becomes a response |

The runtime feeds requests in and emits responses (see [Runtimes](/guide/runtimes)). The app itself never
touches globals or output. A `HEAD` request is routed like a `GET`; `App` drops the response body and
keeps its size as `Content-Length`.

<ArchifyDiagram name="request-lifecycle" title="A request through Plumber PHP, in worker mode" :height="560" />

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

The database layer and the FrankenPHP worker runtime are [packages](/guide/packages) of their own:
`Plumber\Database` (plumberphp/database) and `Plumber\FrankenPhp`
(plumberphp/frankenphp).

<ArchifyDiagram name="packages" title="Core, the packages, and where yours plug in" :height="640" />

## Conventions

One type per file. Inside each module, types are grouped by role (core has no `Dto\` or `Entity\`; those are for your app, as in the example):

| Sub-namespace | Holds |
|---|---|
| `Contract\` | interfaces (`…Interface`) |
| `Enum\` | enums |
| `ValueObject\` | immutable values compared by content (`Headers`, `RouteMatch`, `Row`) |
| `Dto\` | validated input carried between layers |
| `Entity\` | objects with identity |
| `Error\` | expected failures returned in `Result::err()`, never thrown |
| `Exception\` | thrown types: defects, infrastructure, HTTP errors |
| `Internal\` | `@internal` helpers, not part of the public API |

**Expected failures are values, defects are exceptions.** A missing row, a taken email or a route that
doesn't match comes back as an `Err` from [result-php](https://nandordudas.github.io/result-php/); a
broken invariant, an unreachable database or a bug throws.

## Defaults the app registers

`new App($container)` binds `App`, `Router` and `RouterInterface` (always its own router), and registers
these unless you bound them first:

- `Psr\Log\LoggerInterface` → `ErrorLogger`
- the six PSR-17 factory interfaces → one shared `HttpFactory`

Packages add their own bindings through `$app->extend(...)`: [events](/events/) binds the PSR-14 dispatcher
and listener provider.

`Responder` is autowired from those, so binding a different PSR-17 factory or logger before the first
request changes what the whole pipeline uses.

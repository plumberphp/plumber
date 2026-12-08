<p align="center">
  <img src="docs/public/logo.png" alt="plumber-php mascot, a plumber holding a wrench and a pipe" width="180">
</p>

# plumber-php

**Docs:** [nandordudas.github.io/plumber-php](https://nandordudas.github.io/plumber-php/) ·
[Benchmarks](https://nandordudas.github.io/plumber-php/reference/benchmarks) ·
[Security](https://nandordudas.github.io/plumber-php/reference/security) ·
[Packagist](https://packagist.org/packages/nandordudas/plumber-php)

```sh
composer require nandordudas/plumber-php
```

A small, strictly typed PHP 8.5 micro-framework for JSON APIs, built on PSR standards: its own
PSR-7/PSR-17 implementation, PSR-15 middleware, a PSR-11 container, PSR-3 logging and PSR-14 events.
Everything that needs an extension of its own ships as a separate package, so core stays small:

| Package | Adds |
|---|---|
| [`nandordudas/plumber-database`](https://github.com/nandordudas/plumber-database) | a Result-based PDO layer with MySQL, PostgreSQL and SQLite drivers, worker-safe reconnects |
| [`nandordudas/plumber-frankenphp`](https://github.com/nandordudas/plumber-frankenphp) | the FrankenPHP worker runtime: boot once, serve many requests |
| [`nandordudas/plumber-mcp`](https://github.com/nandordudas/plumber-mcp) | an MCP server that lets coding agents read the running app's routes and container, and send it requests |

```php
$app = new App(new Container(), debug: true);

$app->middleware(JsonBodyParser::class);
$app->get('/hello/{name?}', static fn(string $name = 'world'): array => ['message' => "Hello, {$name}!"]);
$app->controllers(UserController::class);

new SapiRuntime()->run($app);              // public/index.php: one request per script
new FrankenPhpWorkerRuntime()->run($app);  // worker.php: boot once, serve many (plumber-frankenphp)
```

## AI agents

plumber-php ships an agent skill (`skills/plumber-php`) that teaches coding agents (Claude Code, Cursor,
Codex, GitHub Copilot) the framework's rules: the composition root, constructor injection, endpoints with
typed `Result` errors, worker-mode safety, and a review checklist. [plumber-mcp](https://github.com/nandordudas/plumber-mcp)
lets the agent ask the running app instead of guessing, and the docs are published as
[llms.txt](https://nandordudas.github.io/plumber-php/llms.txt).

```sh
npx skills add nandordudas/plumber-php
composer require --dev nandordudas/plumber-mcp
claude mcp add --scope project plumber -- php vendor/bin/plumber-mcp bootstrap.php
```

More, including copy-paste prompts for starting a project with Claude Code:
[AI agents](https://nandordudas.github.io/plumber-php/guide/ai-agents).

## Architecture

| Namespace | Contents |
|---|---|
| `Http\Message` | PSR-7: `AbstractMessage`, `AbstractRequest`, `Request`, `ServerRequest`, `Response`, `Stream`, `Uri`, `UploadedFile` |
| `Http\Factory` | `HttpFactory`: all six PSR-17 factories |
| `Http` | `ServerRequestCreator` (lenient, never throws on client input), `Responder` (JSON/text/204/redirect) |
| `Http\Enum` · `Http\ValueObject` · `Http\Exception` | `Method`, `Status` · `Headers` · `HttpException` |
| `Routing` | `Router`, `Route` (path compiler), `HandlerInvoker`, `Attribute\Route` |
| `Routing\Contract` · `Routing\Error` · `Routing\ValueObject` | `RouterInterface` · `RouteNotFound`, `MethodNotAllowed` · `RouteMatch` |
| `Middleware` | PSR-15: `Pipeline`, `ErrorMiddleware`, `RoutingMiddleware`, `RouteHandler`, `JsonBodyParser`, `CallableMiddleware`, `LazyMiddleware` |
| `Container` · `Container\Exception` | PSR-11 `Container` (`set`, `factory`, `instance`, typed `make`, autowiring) · `ContainerException`, `NotFoundException` |
| `Runtime` · `Runtime\Contract` | `SapiRuntime`, `SapiEmitter`, `LastResort` (the guard for runtimes of your own) · `RuntimeInterface`, `EmitterInterface` |
| `Log` | `ErrorLogger`, a PSR-3 logger writing to `error_log` (stderr in Docker) |
| `Event` | PSR-14: `EventDispatcher`, `ListenerProvider` (listeners by class, parent or interface; lazy class listeners) |

### Conventions

One type per file. Inside each module, types are grouped by role:

| Sub-namespace | Holds |
|---|---|
| `Contract\` | interfaces (`…Interface`) |
| `Enum\` | enums |
| `ValueObject\` | immutable values compared by content (`Headers`, `RouteMatch`, `Row`) |
| `Dto\` | validated input carried between layers (`NewUser`) |
| `Entity\` | objects with identity (`User`) |
| `Error\` | expected failures returned in `Result::err()`, never thrown |
| `Exception\` | thrown types: defects, infrastructure, HTTP errors |
| `Internal\` | `@internal` helpers, not part of the public API |
| `Repository\`, `UseCase\` | (example app) persistence implementations, application actions |

Abstract base classes start with `Abstract`.

`App` implements `RequestHandlerInterface`; its pipeline is
`ErrorMiddleware → your global middleware → RoutingMiddleware → route middleware → handler`.
Every default it registers in the container (logger, router, PSR-17 factories) can be overridden
by binding the interface before the first request.

### Routes

`/users/{id}`, constraints `{id:\d+}`, optional `{slug?}` or `{year?:\d{4}}`, catch-all
`{path:.+}`; groups with a prefix and middleware; named routes with `RouterInterface::url()`;
automatic `HEAD`; 404, 405 with `Allow`, 501 for unknown methods.

Handler arguments are resolved by name from route parameters (cast to `int`/`float`/`bool`/backed
enum or the first fitting member of a union, canonical spellings only: `42` but not `042`, `+42` or
`-0`; 404 when the value doesn't fit), the `ServerRequestInterface` by type, and anything else from
the container. Return a PSR-7 response, an array or `JsonSerializable` (JSON), a string (text) or
`null` (204). Parameters arrive percent-decoded, so `..` and `/` (in catch-alls) are possible:
validate them before touching the filesystem.

### Failure handling

- `ErrorMiddleware` answers every failure with JSON; unexpected ones (not an `HttpException`) are
  logged. The runtimes add a last guard for what escapes the pipeline (a misconfigured container).
- A route regex that hits a PCRE limit (a catastrophic constraint) is a logged 500, never a silent
  404 or another route's match.
- `ErrorLogger` escapes control characters in context values and exception messages: request data
  can't forge log lines.
- `JsonBodyParser` caps the body (1 MiB → 413) and the nesting (64 → 400), and keeps integers beyond
  `PHP_INT_MAX` as strings.
- `plumber-database` drops a lost connection (idle timeout, restart) so the next query reconnects,
  and never re-sends a statement that may have run: a long-lived worker survives a database restart.

## Example app (`example/`)

`bootstrap.php` is the composition root: it binds interfaces to implementations and nothing else
knows concrete classes.

- `User\Contract\UserRepositoryInterface` → `User\Repository\PdoUserRepository` or `InMemoryUserRepository` (`USER_STORAGE=memory`)
- `Shared\Contract\ClockInterface` → `SystemClock`; `DatabaseInterface` → `Database` over the `MySql` driver (plumber-database)
- `User\UseCase\RegisterUser` (validates into `User\Dto\NewUser`, stores a `User\Entity\User`, fails with `User\Error\*`) injected into a controller method
- `RequestId` global middleware, `RequireApiKey` group middleware built by an explicit factory
  (configuration can't be autowired)
- attribute routes, a closure route, an `/admin` group, an enum route parameter (`/time/{format}`)

## Docker

Built on [`serversideup/php:8.5-frankenphp`](https://serversideup.net/open-source/docker-php/):
unprivileged `www-data` on port 8080, Caddy, health check on `/up`.

```sh
cp .env.example .env                  # optional; API_KEY, USER_STORAGE, DB_*, USER_ID/GROUP_ID
docker compose up -d --wait           # development: bind mount, classic mode, debug, installs vendor on first start
curl localhost:8080/users

# production image: opcache, worker mode, no dev dependencies, no bind mount; needs API_KEY and DB_PASSWORD
API_KEY=$(openssl rand -hex 32) DB_PASSWORD=… docker compose -f compose.yaml -f compose.production.yaml up -d --build --wait
```

Development publishes the port on `127.0.0.1` only (`APP_BIND`), as its error responses carry stack
traces. The production image keeps code and vendor root-owned and drops Composer;
`compose.production.yaml` runs it read-only (tmpfs for `/tmp`, `/config`, `/data`), with no
capabilities and `no-new-privileges`. `TRUSTED_PROXY=off` takes the client address from the TCP peer;
behind a real proxy, set it to that proxy's preset. TLS, request-size limits at the edge and rate
limiting belong to the proxy in front.

Worker mode is wired in Caddy, not detected in PHP: the production stage sets
`CADDY_PHP_SERVER_OPTIONS="import /etc/frankenphp/plumber/worker.caddyfile"`, whose
`worker { file …/example/worker.php  match * }` sends every request to the worker entry.
Shared container services live across requests there: keep per-request state on the request
(attributes), never in shared services.

MariaDB applies `example/database/*.sql` on the first start of an empty volume.

## Layout

| Path | Contents |
|---|---|
| `src/` | the framework (`NandorDudas\Plumber`) |
| `example/` | runnable API using it through a Composer path repository, with plumber-database and plumber-frankenphp from Packagist |
| `packages/view/` | parked template renderer, not wired in (API/CLI scope for now) |
| `docker/` | dev entrypoint script, Caddy worker snippet |
| `tests/` | Pest suite: unit tests per class, feature tests through `App::handle()` |

## Quality

```sh
composer install
composer check     # validate, mago format --check, lint, analyze, tests
composer test      # the Pest suite: tests/Unit, tests/Feature
composer coverage  # fails under 98% line coverage; needs pcov or Xdebug
```

## License

MIT, see [LICENSE](LICENSE). Security reports: [SECURITY.md](SECURITY.md). Contributing: [CONTRIBUTING.md](CONTRIBUTING.md).

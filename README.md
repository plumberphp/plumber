<p align="center">
  <img src="docs/public/logo.png" alt="The Plumber PHP plumber, bearded, smiling, hands on his hips" width="180">
</p>

# Plumber PHP

[![Tests](https://github.com/plumberphp/plumber/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/plumberphp/plumber/actions/workflows/tests.yml)
[![Docs](https://github.com/plumberphp/plumber/actions/workflows/docs.yml/badge.svg?branch=main)](https://plumberphp.dev/)
[![Latest version](https://img.shields.io/packagist/v/plumberphp/core)](https://packagist.org/packages/plumberphp/core)
[![Total downloads](https://img.shields.io/packagist/dt/plumberphp/core)](https://packagist.org/packages/plumberphp/core/stats)
[![PHP version](https://img.shields.io/packagist/dependency-v/plumberphp/core/php)](https://packagist.org/packages/plumberphp/core)
[![License](https://img.shields.io/packagist/l/plumberphp/core)](LICENSE)

**Docs:** [plumberphp.dev](https://plumberphp.dev/) ·
[Benchmarks](https://plumberphp.dev/reference/benchmarks) ·
[Security](https://plumberphp.dev/reference/security) ·
[Packagist](https://packagist.org/packages/plumberphp/)

```sh
composer require plumberphp/core
```

A small, strictly typed PHP 8.5 micro-framework for JSON APIs, built on PSR standards: its own
PSR-7/PSR-17 implementation, PSR-15 middleware, a PSR-11 container and PSR-3 logging; PSR-14 events come
with `plumberphp/events`.
Everything that needs an extension of its own ships as a separate package, so core stays small:

| Package | Adds |
|---|---|
| [`plumberphp/events`](https://plumberphp.dev/events/) | PSR-14 events: a listener provider resolving listeners from the container, a synchronous dispatcher |
| [`plumberphp/rabbitmq`](https://plumberphp.dev/rabbitmq/) | RabbitMQ: queued jobs with retries and a failed queue, events over a topic exchange |
| [`plumberphp/redis`](https://plumberphp.dev/redis/) | Redis: a PSR-16 cache, a reliable job queue, the Predis client |
| [`plumberphp/database`](https://plumberphp.dev/database/) | a Result-based PDO layer with MySQL, PostgreSQL and SQLite drivers, worker-safe reconnects |
| [`plumberphp/frankenphp`](https://plumberphp.dev/frankenphp/) | the FrankenPHP worker runtime: boot once, serve many requests |
| [`plumberphp/codegen`](https://plumberphp.dev/codegen/) | typed route-handler constants for controllers, so an IDE completes `[UserController::class, 'store']` |
| [`plumberphp/mcp`](https://plumberphp.dev/mcp/) | an MCP server that lets coding agents read the running app's routes and container, and send it requests |

```php
use Plumber\{App, Http\Enum\Status, Http\Exception\HttpException, Middleware\JsonBodyParser};

$app = new App();

$app->middleware(JsonBodyParser::class);
$app->get('/hello/{name?}', static fn(string $name = 'world'): array => ['message' => "Hello, {$name}!"]);

$orders = [1 => ['id' => 1, 'item' => 'tea']];
$app->get('/orders/{id:\d+}', static fn(int $id): array => $orders[$id]
    ?? throw new HttpException(Status::NotFound, "Order {$id} does not exist."));

$app->run(); // public/index.php: one request per script
```

`GET /hello/ada` answers `{"message":"Hello, ada!"}`, `GET /orders/1` answers `{"id":1,"item":"tea"}` and
`GET /orders/2` answers `404 {"error":"Order 2 does not exist."}`. A handler returns an array (JSON), a string,
`null` (204) or a PSR-7 response. For a long-lived worker, `$app->run(new FrankenPhpWorkerRuntime(maxRequests: 10_000))`
in `worker.php` serves the same `$app` ([plumberphp/frankenphp](https://plumberphp.dev/frankenphp/)).
A full walk-through: [`packages/core/README.md`](packages/core/README.md) and
[Getting started](https://plumberphp.dev/guide/getting-started).

## AI agents

Every package ships an agent skill (`packages/*/skills/`); core's `plumber-php` teaches coding agents (Claude Code, Cursor,
Codex, GitHub Copilot) the framework's rules: the composition root, constructor injection, endpoints with
typed `Result` errors, worker-mode safety, and a review checklist. [plumberphp/mcp](https://plumberphp.dev/mcp/)
lets the agent ask the running app instead of guessing, and the docs are published as
[llms.txt](https://plumberphp.dev/llms.txt).

```sh
npx skills add plumberphp/plumber
composer require --dev plumberphp/mcp
claude mcp add --scope project plumber -e APP_DEBUG=1 -- php vendor/bin/plumber-mcp bootstrap.php
```

More, including copy-paste prompts for starting a project with Claude Code:
[AI agents](https://plumberphp.dev/guide/ai-agents).

## Architecture

| Namespace | Contents |
|---|---|
| `Http\Message` | PSR-7: `AbstractMessage`, `AbstractRequest`, `Request`, `ServerRequest`, `Response`, `Stream`, `Uri`, `UploadedFile` |
| `Http\Factory` | `HttpFactory`: all six PSR-17 factories |
| `Http` | `ServerRequestCreator` (lenient, never throws on client input), `Responder` (JSON/text/204/redirect) |
| `Http\Enum` · `Http\ValueObject` · `Http\Exception` | `Method`, `Status` · `Headers` · `HttpException` |
| `Routing` | `Router`, `RouteDefinition` (a registered route), `Attribute\Route` |
| `Routing\Contract` · `Routing\Error` · `Routing\ValueObject` | `RouterInterface` · `RouteNotFound`, `MethodNotAllowed` · `RouteMatch` |
| `Middleware` | PSR-15 `JsonBodyParser`; the pipeline, error handling and routing layers are `Middleware\Internal` |
| `Container` · `Container\Exception` | PSR-11 `Container` (`set`, `factory`, `instance`, `fallback`, typed `make`, autowiring) · `ContainerException`, `NotFoundException` |
| `Runtime` · `Runtime\Contract` | `SapiRuntime`, `SapiEmitter`, `LastResort` (the guard for runtimes of your own) · `RuntimeInterface`, `EmitterInterface` |
| `Log` | `ErrorLogger`, a PSR-3 logger writing to `error_log` (stderr in Docker) |
| `Contract` | `ExtensionInterface`: what `$app->extend()` takes; packages (events, …) plug in through it · `JobInterface`: a job for the queue packages |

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
`null` (204). Parameters arrive percent-decoded, so any parameter, not only a catch-all, can contain `/`, `..`
and NUL: constrain or validate them before touching the filesystem.

### Failure handling

- `ErrorMiddleware` answers every failure with JSON; unexpected ones (not an `HttpException`) are
  logged. The runtimes add a last guard for what escapes the pipeline (a misconfigured container).
- A route regex that hits a PCRE limit (a catastrophic constraint) is a logged 500, never a silent
  404 or another route's match.
- `ErrorLogger` escapes control characters in context values and exception messages: request data
  can't forge log lines.
- `JsonBodyParser` caps the body (128 KiB → 413) and the nesting (64 → 400), and keeps integers beyond
  `PHP_INT_MAX` as strings.
- `plumberphp/database` drops a lost connection (idle timeout, restart) so the next query reconnects,
  and never re-sends a statement that may have run or replaces a connection inside a transaction or
  lock: a long-lived worker survives a database restart.

## Example app (`examples/app/`)

`bootstrap.php` is the composition root: it binds interfaces to implementations and nothing else
knows concrete classes.

- `User\Contract\UserRepositoryInterface` → `User\Repository\PdoUserRepository` or `InMemoryUserRepository`
  (`USER_STORAGE=memory`; it forgets everything between requests under `SapiRuntime`)
- `Shared\Contract\ClockInterface` → `SystemClock`; `DatabaseInterface` → `Database` over the `MySql` driver (plumberphp/database)
- `User\UseCase\RegisterUser` (validates into `User\Dto\NewUser`, stores a `User\Entity\User`, fails with `User\Error\*`) injected into a controller method
- `RequestId` global middleware, `RequireApiKey` group middleware built by an explicit factory
  (configuration can't be autowired)
- `Events` (plumberphp/events): `User\Listener\LogRegistration` listens to `User\Event\UserRegistered`
- `Task\Repository\PdoTaskRepository` + `TaskController`: a realtime collection (REST writes, a resumable SSE
  change feed) behind the plain ES-module page at `/live`
- `/v1`: a JSON:API resource ([API patterns](https://plumberphp.dev/guide/api-patterns)): cursor pagination
  (`User\UseCase\ListUsers`, `JsonApi\Page`, `JsonApi\CursorLinks`; the controller calls one use case per endpoint and maps errors in `Http\Presenter\UserProblems`), ETag and `If-Match`, field errors that
  point into the document, `Idempotency-Key`, rate limits, signed webhooks, health, tracing and API-key
  extensions (`Extension\`), and a user lifecycle as a state machine
- `Order\` + `OrderController`: marketplace orders (Temu, Kaufland, WooCommerce) from a webhook, split into stages. With
  `RABBITMQ_URL` the webhook only queues the payload (`Intake\QueuedOrderIntake`, plumberphp/rabbitmq) and
  `bin/queue-worker.php` runs `Job\IntakeOrder` then `Job\AcceptOrder`, which announces `Event\OrderAccepted` on the
  broker; without it, `InlineOrderIntake` does the same in the request. With `REDIS_URL`, orders
  (`Repository\RedisOrderRepository`, `SET NX` as the duplicate check) and rate limit counters
  (`Extension\RateLimit\Store\RedisRateLimitStore`) live in Redis (plumberphp/redis)
- `Realtime\`: the SSE feed (`Sse\EventStream`) and a WebSocket server (`WebSocket\`)
- attribute routes, a closure route, an `/admin` group, an enum route parameter (`/time/{format}`)

## Docker

Built on [`serversideup/php:8.5-frankenphp`](https://serversideup.net/open-source/docker-php/):
unprivileged `www-data` on port 8080, Caddy, health check on `/up`. The Dockerfile, compose files and
`docker/` live in `examples/app/`; the image is built from the repository root, which holds `packages/`.

```sh
cd examples/app
cp .env.example .env                  # optional; API_KEY, USER_STORAGE, DB_*, USER_ID/GROUP_ID
docker compose up -d --wait           # development: bind mount, classic mode, debug, installs vendor on first start
curl localhost:8080/users

# the order flow on Redis and RabbitMQ: two queue workers (orders.intake, orders.accept) start with them. An order
# must be signed with its marketplace's secret (WooCommerce's here), and showing one takes the API key
export WOOCOMMERCE_WEBHOOK_SECRET=$(openssl rand -hex 32)
REDIS_URL=redis://redis:6379/0 RABBITMQ_URL=amqp://plumber:plumber@rabbitmq:5672 docker compose --profile services up -d --build
order='{"id":301,"total":"12.00"}'
signature=$(printf %s "$order" | openssl dgst -sha256 -hmac "$WOOCOMMERCE_WEBHOOK_SECRET" -binary | base64)
curl -d "$order" -H 'Content-Type: application/json' -H "X-Signature: $signature" localhost:8080/webhooks/orders/woocommerce   # 202
curl -H 'Authorization: Bearer change-me' localhost:8080/orders/woocommerce/301                                          # accepted
# RabbitMQ management UI: http://localhost:15672 (plumber / plumber); docker compose --profile services down -v removes it all

# production image: opcache, worker mode, no dev dependencies, no bind mount; needs API_KEY and DB_PASSWORD
API_KEY=$(openssl rand -hex 32) DB_PASSWORD=… docker compose -f compose.yaml -f compose.production.yaml up -d --build --wait
```

Try the API (the development `API_KEY` is `change-me`; the `/admin` routes want it as a Bearer token):

```sh
curl -i -X POST -H 'Content-Type: application/json' -d '{"name":"Ada","email":"ada@example.com"}' localhost:8080/users
# 201 {"id":1,"name":"Ada","email":"ada@example.com","created_at":"…"}, header location: /users/1
# the same body again: 409 {"error":"ada@example.com is already registered."}
# {"name":"","email":"x"}: 422 {"errors":{"name":"…","email":"…"}}
curl -i -X DELETE localhost:8080/admin/users/1                                  # 401, header www-authenticate: Bearer
curl -i -X DELETE -H 'Authorization: Bearer change-me' localhost:8080/admin/users/1   # 204
```

The `/v1` JSON:API resource ([API patterns](https://plumberphp.dev/guide/api-patterns)) wants a key with the
`users:read` / `users:write` scope; the development `API_KEY` has every scope:

```sh
H='Authorization: Bearer change-me'
curl -i -H "$H" -H 'Content-Type: application/vnd.api+json' -H 'Idempotency-Key: 1' -X POST localhost:8080/v1/users \
  -d '{"data":{"type":"users","attributes":{"name":"Ada","email":"ada@example.com"}}}'
# 201, headers Location and ETag; the same Idempotency-Key replays the stored response
curl -H "$H" 'localhost:8080/v1/users?page[size]=2'                 # a page, with first/prev/next links
curl -H "$H" 'localhost:8080/v1/users?page[size]=2&page[after]=2'   # the next one: the cursor is the last id seen
curl -i -H "$H" -H 'If-None-Match: "1"' localhost:8080/v1/users/1   # 304 while the ETag still matches
curl -i -H "$H" -X POST localhost:8080/v1/users/1/suspend -H 'If-Match: "1"'   # the lifecycle: suspend, reactivate, close
curl localhost:8080/health/ready                                     # database check; /health/live and /up need no key
```

Configuration: `API_KEYS` (`name:key:scope scope;…`, several keys with their own scopes), `RATE_LIMIT`
(requests per minute per key, default 120), `WEBHOOK_SECRET` and `WEBHOOK_URL` (send each new user as a signed
`user.registered` webhook). The `database/*.sql` migrations run only on a fresh volume; an older database needs
`003`–`005` applied by hand or `docker compose down -v`.

Development publishes the port on `127.0.0.1` only (`APP_BIND`), as its error responses carry stack
traces. The production image keeps code and vendor root-owned and drops Composer;
`compose.production.yaml` runs it read-only (tmpfs for `/tmp`, `/config`, `/data`), with no
capabilities and `no-new-privileges`. `TRUSTED_PROXY=off` takes the client address from the TCP peer;
behind a real proxy, set it to that proxy's preset. TLS, request-size limits at the edge and rate
limiting belong to the proxy in front.

Worker mode is wired in Caddy, not detected in PHP: the production stage sets
`CADDY_PHP_SERVER_OPTIONS="import /etc/frankenphp/plumber/worker.caddyfile"`, whose
`worker { file …/examples/app/worker.php  match * }` sends every request to the worker entry.
Shared container services live across requests there: keep per-request state on the request
(attributes), never in shared services.

MariaDB applies `examples/app/database/*.sql` on the first start of an empty volume.

## Layout

This is a monorepo. Each `packages/<name>` is published from a read-only split
(`github.com/plumberphp/<name>`) as `plumberphp/<name>`; all packages share one version.

| Path | Contents |
|---|---|
| `packages/core/` | the framework (`Plumber\`), its tests and the `plumber-php` agent skill |
| `packages/events/`, `database/`, `frankenphp/`, `codegen/`, `mcp/` | the extensions: each with `src/`, `tests/`, `docs/` (served at `/<name>/`) and `skills/` |
| `docs/` | the VitePress site: core guide, reference, and the package pages pulled in from `packages/*/docs` |
| `examples/app/` | runnable API using the packages through a Composer path repository, with its Docker setup |
| `examples/starter/` | the template `composer create-project plumberphp/starter` copies: SQLite, a worker, Docker, [deployed to Fly.io](https://plumberphp.dev/guide/deployment) |
| `examples/encryption/` | marketplace orders with the buyer encrypted, key rotation, on SQLite, MySQL, MariaDB or PostgreSQL ([walkthrough](https://plumberphp.dev/database/encryption)) |
| `examples/feed/` | a product feed of any size streamed as XML from SQLite, in flat memory, resumable as a prebuilt file ([walkthrough](https://plumberphp.dev/database/feed)) |
| `bench/` | benchmarks |

## Quality

```sh
composer install
composer check     # validate (root + every package), mago format --check, lint, analyze, tests
composer test      # the Pest suite, one testsuite per package: pest --test-directory=packages --testsuite=database
composer coverage  # fails under 98% line coverage; needs pcov or Xdebug
pnpm install && pnpm docs:dev   # the docs site
```

## License

MIT, see [LICENSE](LICENSE). Security reports: [SECURITY.md](SECURITY.md). Contributing: [CONTRIBUTING.md](CONTRIBUTING.md).

---
description: "Every change to make when you upgrade a Plumber PHP app from 0.8 to 1.0, package by package, with a link to the notes for older releases."
---

# Upgrading

## Upgrading to 1.1

Nothing in your code changes. `plumberphp/redis` needs Predis 3.9 or later: earlier versions have
[security advisories](https://github.com/predis/predis/security/advisories). `composer update -W "plumberphp/*"`
brings it in.

## Upgrading to 1.0

1.0 is the first release with a compatibility promise: [Versioning](/reference/versioning) says what 1.x keeps
stable. Require every `plumberphp/*` package at `^1.0`. Nearly every change below fails loudly, at boot or on
the first call, with a message that says what to write instead.

**Core**

| 0.8 | 1.0 |
| --- | --- |
| entry scripts called `$app->handlePhpErrors()`, then `new SapiRuntime(logger: $logger)->run($app)` | `$app->run()`, or `$app->run(new FrankenPhpWorkerRuntime(maxRequests: 10_000))`: it installs the PHP error handlers, checks the routes, and hands the runtime the app's logger. `handlePhpErrors()` and the runtimes' `logger:` argument are gone |
| an app that never called `handlePhpErrors()` let PHP print a warning and carry on | `run()` turns the warning into a logged 500. Calling a runtime yourself, `new SapiRuntime()->run($app)`, still skips the handlers |
| a runtime of your own: `run(RequestHandlerInterface $handler): void` | `run(RequestHandlerInterface $handler, ?LoggerInterface $logger = null): void`; pass `$logger` on to `LastResort::serve()` |
| `Plumber\Routing\Route`, which `get()`, `map()` … return | `Plumber\Routing\RouteDefinition`; the attribute stays `Plumber\Routing\Attribute\Route` |
| `Pipeline`, `ErrorMiddleware`, `RoutingMiddleware`, `RouteHandler`, `CallableMiddleware`, `LazyMiddleware` (`Plumber\Middleware`), `HandlerInvoker` (`Plumber\Routing`), `PhpErrors` (`Plumber\Log`) | moved under `Internal\`, not public API: `App` builds them |
| a second route with the same method and path pattern, or the same name, was never reached | `run()` throws `LogicException` naming both (`$app->router->compile()` checks without serving) |
| a class-typed parameter with a default was autowired anyway: `DateTimeZone $tz = new DateTimeZone('UTC')` threw | its binding, else its default, else autowiring; constructors and route handlers alike |
| `$container->fallback([$id => $object])` | `$container->fallback([$id => static fn(Container $c): Foo => …])`: lazy shared factories |
| — | `Plumber\Contract\JobInterface`, which the queue packages require of a job |
| `new HttpException(200)` passed, though a 4xx or 5xx was documented | throws `InvalidArgumentException`. `HttpException` and `Responder`'s `json()`, `text()` and `redirect()` also take a `Plumber\Http\Enum\Status` case: `->json($note, Status::Created)` |
| — | `Plumber\ValueObject\RetryPolicy`: how the Redis and RabbitMQ queues retry a job, checked when built |
| `Stream::fromFile($path, 'wb')`: an fopen() mode string | `Stream::fromFile($path, FileMode::WriteTruncate)`: a `Plumber\Http\Enum\FileMode` case. `HttpFactory::createStreamFromFile()` takes a case too, or PSR-17's string |

Also since 0.8.2: `SapiEmitter` throws before the first header when the body can't be read, and the bare 500
`LastResort` sends drops the headers the failed request had set.

**Database**

| 0.8 | 1.0 |
| --- | --- |
| `MySql::fromEnvironment()` and `Postgres::fromEnvironment()` returned `Result<self, MissingSetting\|InvalidSetting>` | return the driver or throw `Exception\InvalidConfiguration` (an `InvalidArgumentException` naming the variable), as the constructors now do. `Error\MissingSetting` and `Error\InvalidSetting` are gone. New: `Sqlite::fromEnvironment()` reads `DB_PATH` |
| `fromEnvironment()` connected to any `DB_HOST` without `DB_SSL_CA`: MySQL in plain text, PostgreSQL with libpq's `prefer`, which accepts any certificate | throws `InvalidConfiguration` naming `DB_SSL_CA` unless the host is `localhost`, a loopback address or a PostgreSQL socket directory, with no `PGHOSTADDR` elsewhere and no `PGSERVICE`. Set `DB_SSL_CA`, or `DB_SSLMODE=disable` on a network you trust (MySQL reads `DB_SSLMODE` now: `disable` or `verify`); libpq's own `PGSSLMODE` doesn't count, and `DB_SSLMODE=disable` next to `DB_SSL_CA` throws |
| `lastInsertId(): string` | `lastInsertId(): int`, positive; `LogicException` when there is no generated id. Drop the `(int)` casts |
| multi-statement SQL (schema, migrations) needed a raw PDO next to the `Database` | `$db->script($sql)`: unprepared, never given request data |
| a `DatabaseInterface` of your own | implements `script()` and the `int` `lastInsertId()` |
| `json_encode()` of a `Row` sent every column it held, `{"columns": …}` | throws `LogicException`: map the row to a type of your own |
| MySQL errors 1927 and 2055 and PostgreSQL's `25P03` were plain query failures | count as a lost connection, like 2006 |

**Events**

| 0.8 | 1.0 |
| --- | --- |
| `listen()` before `extend()` threw | buffered until `extend()`: `$app->extend(new Events()->listen(A::class, B::class))`. A listener the provider refuses throws at `extend()` |

**Redis**

| 0.8 | 1.0 |
| --- | --- |
| `$queue->push(…)`, `$queue->work(…)` | `$queue->dispatch(…)`, `$queue->run(…)` |
| a job was any class with `__invoke(array $payload)` | implements `Plumber\Contract\JobInterface`: `dispatch()` throws `InvalidArgumentException` for another class, and the worker parks a queued one in the failed list without building it |
| keys started `plumber:cache:` and `plumber:queue:`, whatever the app | `new Redis(prefix: 'app1:')` sets both: `app1:cache:`, `app1:queue:` |
| `new Redis($dsn, maxAttempts: 5, backoffMs: 2_000)`, and the same numbers for `new Queue(…)`, before its `$prefix` | one `RetryPolicy` instead: `new Redis($dsn, new RetryPolicy(maxAttempts: 5, backoffMs: 2_000))`, `new Queue($redis, $container, $logger, $retry, $prefix)` |
| `extend()` always rebound `Queue`, so a custom one went after it | `Predis\ClientInterface`, the cache and `Queue` are bound only if you haven't: bind yours before `extend()` |
| `persistent=1` in the DSN kept one socket per php-fpm process, with whatever each request left on it | `new Redis()` throws `InvalidArgumentException`: drop `persistent`. A FrankenPHP worker keeps its connection anyway |

**RabbitMQ**

| 0.8 | 1.0 |
| --- | --- |
| `$subscriber->listen($queue, $bindingKey, $handler, max: 10)` | `$subscriber->run($queue, $bindingKey, $handler, maxEvents: 10)` |
| a job was any class with `__invoke(array $payload)` | implements `JobInterface`, as for Redis: refused at `dispatch()`, parked by the worker |
| `new RabbitMq($config, maxAttempts: 5, backoffMs: 2_000)` | `new RabbitMq($config, new RetryPolicy(maxAttempts: 5, backoffMs: 2_000))` |
| `new Worker($connection, $jobs, $container, $logger, $maxAttempts, $backoffMs)` | `new Worker($connection, $container, $logger, $retry)` |
| `Jobs::publish()`, `Jobs::fail()` | removed: `Jobs` keeps only `dispatch()`; retrying and parking are internal |
| `$connection->channel()`, `$connection->run($work)`: php-amqplib's channel | internal, outside the 1.x promise. For a channel of your own (declaring or purging queues), open a php-amqplib connection from `Config` (`host`, `port`, `user`, `password()`, `vhost`) |
| `Config::$password`, `RabbitMq::$config` | `Config::password()`, kept out of dumps, `var_export()` and `serialize()`; `$config` is private |
| `Plumber\RabbitMq\PublishRefused` | `Plumber\RabbitMq\Exception\PublishRefused` |
| the retry delay doubled without a cap | capped by `RetryPolicy`'s `maxBackoffMs`, one hour by default |
| `extend()` always rebound `Connection`, `Jobs` and `Worker`, so a custom one went after it | bound only if you haven't: bind yours before `extend()` |

Also since 0.8.2: a job redelivered because its worker died mid-run counts as a failed attempt, so a job that
kills the worker is parked after `maxAttempts` runs instead of looping.

**MCP and codegen**

| 0.8 | 1.0 |
| --- | --- |
| `Plumber\Mcp\{AppTools, McpServer, Cli}`, `Plumber\Codegen\{Actions, Routes, Cli, Error\GenerationFailed}` | internal: each package promises its command line (and the tools, or the generated code), not its classes |
| `plumber-mcp` served any app | refuses one without `debug: true`: set `APP_DEBUG=1` in the server's environment, or pass `--allow-production` |
| `send_request` took a full URL and any header value | a path with an optional query string; header values are strings |
| `plumber-codegen actions` deleted any file in the target that mentioned its marker | only files that start with its header |
| `plumber-codegen routes` overwrote whatever was at the target path | refuses a file it didn't write, and exits 1 without plumberphp/core |

## Upgrading to 0.8 and earlier

The notes for 0.8, 0.7, 0.6, 0.5, 0.4 and the move to `plumberphp/*` stay with the code they describe, in the
[v0.8.2 tree](https://github.com/plumberphp/plumber/blob/v0.8.2/docs/guide/upgrading.md). Upgrade to 0.8.2
first, then follow the 1.0 section above.

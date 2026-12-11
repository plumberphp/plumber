---
description: "Core and its first-party packages, extension points with a worked extension, the monorepo and its single version, writing your own package, upgrade notes."
---

# Packages

Core is the HTTP framework and nothing else: routing, middleware, the container, logging and the
PSR-7 messages, on PHP 8.5 with `ext-uri`. Anything that needs a PHP extension, a server or a dependency
of its own ships as a **package** you add with Composer when you need it. A package hooks into the app
through an **extension**: a small class that adds services, middleware or routes at boot.

| Package | Adds | Requires |
| --- | --- | --- |
| [`plumberphp/core`](https://packagist.org/packages/plumberphp/core) | the framework | PHP 8.5, `ext-uri`, PSR interfaces, result-php |
| [`plumberphp/database`](https://packagist.org/packages/plumberphp/database) | [Database](/database/): `Result`-based PDO layer, MySQL, PostgreSQL and SQLite drivers | `ext-pdo`, result-php (not core) |
| [`plumberphp/events`](https://packagist.org/packages/plumberphp/events) | [Events](/events/): PSR-14 dispatcher and listener provider, listeners from the container | core `^0.7`, `psr/event-dispatcher`, `psr/container` |
| `plumberphp/codegen` | [Codegen](/codegen/): one constant per controller method, so `User::store` is `[UserController::class, 'store']` | `php ^8.5`, `plumberphp/result-php` |
| [`plumberphp/frankenphp`](https://packagist.org/packages/plumberphp/frankenphp) | [`FrankenPhpWorkerRuntime`](/frankenphp/): boot once, serve many | core `^0.7` |
| [`plumberphp/mcp`](https://packagist.org/packages/plumberphp/mcp) | [MCP server](/mcp/) for coding agents: routes, container, requests of the running app | core `^0.7`, `mcp/sdk` `^0.10` |

```sh
composer require plumberphp/core plumberphp/events plumberphp/database plumberphp/frankenphp
composer require --dev plumberphp/mcp
```

`plumberphp/mcp` is a tool for coding agents, not part of the running app, so it goes in `require-dev`.

<ArchifyDiagram name="packages" title="Core, the packages, and where yours plug in" :height="640" />

## Extension points

A package plugs into an app through core's `Contract\ExtensionInterface`: one method,
`register(App $app)`, called by `$app->extend(...)` at boot. It binds the package's services in
`$app->container` and may add middleware or routes; [events](/events/) is the reference implementation.

Every seam is an interface, so a package of yours plugs in the same way the first-party ones do:

| To add | Implement | Register |
| --- | --- | --- |
| a database server | `Database\Contract\DriverInterface` (plumberphp/database) | `new Database(new YourDriver(...))` in the container |
| a server runtime | `Runtime\Contract\RuntimeInterface`, around `LastResort` | your entry script: `new YourRuntime()->run($app)` |
| request handling | PSR-15 `MiddlewareInterface` | `$app->middleware(...)`, a group or a route |
| a service | any class; PSR-11 bindings for interfaces | `$container->set(...)` |
| a reaction to an event | a listener class or closure | `$events->listen(Event::class, Listener::class)` (plumberphp/events) |

See [your own driver](/database/#your-own-driver) and [your own runtime](/guide/runtimes#your-own-runtime)
for complete examples.

### An extension, start to finish

This one adds a `/health` route and a default `HealthCheck` service. The app can replace the default, the
way [events](/events/) lets you bind your own dispatcher: bind only if the container does not have it yet.

```php
// One file per type in a real package; shown together here.
namespace Acme\Health;

use Plumber\App;
use Plumber\Contract\ExtensionInterface;

interface HealthCheck
{
    public function ok(): bool;
}

// The default: if PHP answers, the app is up.
final readonly class AlwaysUp implements HealthCheck
{
    public function ok(): bool
    {
        return true;
    }
}

final readonly class HealthExtension implements ExtensionInterface
{
    public function __construct(private string $path = '/health') {}

    public function register(App $app): void
    {
        if (!$app->container->has(HealthCheck::class)) {
            $app->container->set(HealthCheck::class,
                static fn(): HealthCheck => new AlwaysUp());
        }

        $app->get($this->path,
            static fn(HealthCheck $check): array => ['ok' => $check->ok()]);
    }
}
```

In `bootstrap.php`, after `new App($container)` and before the first request:

```php
$app->extend(new HealthExtension('/healthz')); // GET /healthz -> {"ok":true}
```

An app that binds its own `HealthCheck` first keeps it: with `$container->set(HealthCheck::class, ...)`
ahead of `extend()`, `/healthz` answers with that check. Nothing is registered per request, so the
extension is safe in [worker mode](/guide/runtimes#worker-mode): `register()` runs once at boot.

## One repository, one version

Every first-party package lives in [one repository](https://github.com/plumberphp/plumber), under
`packages/<name>`, next to its tests, docs and agent skill:

```
packages/database/
├── composer.json      # plumberphp/database
├── src/               # Plumber\Database\
├── tests/
├── docs/index.md      # served at /database/
└── skills/plumber-database/SKILL.md
```

Each package is published from a read-only copy of its folder (`github.com/plumberphp/<name>`), so
Packagist and `composer require` see an ordinary package. All packages share one version: a release tags
them together, and `^0.7` of one works with `^0.7` of the others.

## Writing a package

The first-party packages are small templates to copy: [database](https://github.com/plumberphp/plumber/tree/main/packages/database)
and [frankenphp](https://github.com/plumberphp/plumber/tree/main/packages/frankenphp).

- **Depend on the narrowest thing.** plumberphp/database doesn't require core at all; plumberphp/frankenphp
  requires core because it implements `RuntimeInterface`. Interfaces and the public classes below are
  safe to build on; anything marked `@internal` is not.
- **Own your namespace.** `Acme\Health\`, not a sub-namespace of `Plumber\`: that belongs to core and the
  first-party packages.
- **Keep core's rules.** Expected failures are `Result` errors, defects throw; one type per file; the
  first-party packages use Mago and Pest, run by `composer check` in CI.

A package's `composer.json` needs little: its own name and namespace, PHP 8.5 and the narrowest
`plumberphp/*` constraint. Use `^0.7`, the same minor as your core, because every first-party package
shares one version.

```json
{
  "name": "acme/plumber-health",
  "description": "A /health route for plumberphp/core",
  "license": "MIT",
  "type": "library",
  "require": {
    "php": "^8.5",
    "plumberphp/core": "^0.7"
  },
  "autoload": {
    "psr-4": { "Acme\\Health\\": "src/" }
  }
}
```

| Public building block | For |
| --- | --- |
| `Runtime\LastResort` | a runtime's per-request guard: logs what escapes the app, answers 500 |
| `Runtime\SapiEmitter` | sending a PSR-7 response through the SAPI |
| `Http\ServerRequestCreator` | building the request from the superglobals, lenient with client input |
| `Http\Factory\HttpFactory` | all six PSR-17 factories |

## Upgrading to 0.7

The Result library moved to the plumberphp organization: `nandordudas/result-php` ^1 is now
`plumberphp/result-php` ^2.0, and `NandorDudas\Result` is `Plumber\Result`. The commands are under
[Upgrading to plumberphp/*](#upgrading-to-plumberphp). The database package closes two gaps around locks and
keeps values out of encoded errors.

| 0.6 | 0.7 |
| --- | --- |
| `nandordudas/result-php` ^1, `NandorDudas\Result\…` | `plumberphp/result-php` ^2.0, `Plumber\Result\…` |
| `disconnect()` inside `lock()` released the lock while the work went on | throws `LogicException`, as inside `transaction()` |
| a lock inside `transaction()` whose release failed dropped the connection, and the rest of the work ran outside the transaction | the connection is kept until the outermost transaction or lock ends, then dropped |
| `json_encode()` of `RowNotFound` or `ConstraintViolation` included the parameters or the driver's message | `{"sql": …}` and `{"sqlState": …, "driverCode": …}` only |

New: `$app->outerMiddleware()` for middleware that must see every response, error responses included
([Middleware](/guide/middleware)), and `ConstraintViolation::$driverCode`, which tells a duplicate key from a
missing parent row on MySQL ([Errors and defects](/database/#errors-and-defects)).

## Upgrading to 0.6

Every package now refuses input it used to accept silently: a mistake fails at registration or construction with
a message that says how to fix it, instead of misbehaving on the first request.

| 0.5 | 0.6 |
| --- | --- |
| `Plumber\Database\Parameters`, `Plumber\Database\Rows` | `Plumber\Database\Internal\…`, not public API: type against `RowsInterface` |
| Postgres: `DB_SSL_CA` / `sslRootCert:` without `DB_SSLMODE` left the mode to libpq (`prefer`, unverified) | verifies the server and its host name (`verify-full`) |
| `disconnect()` inside `transaction()` let the rest of the work run outside it | throws `LogicException` |
| `transaction()` returned `Ok` after PostgreSQL had rolled the data back | returns an `Err` |
| a malformed route (`{id`, `{}`, `{1a}`, a non-ASCII static path) registered and never matched, or failed per request | throws at registration |
| a handler returning a `Result` sent its value as `200` JSON, an `Err` included | throws: match the `Result` into a response |
| `new SapiEmitter(chunkSize: 0)` dropped the body | throws at construction |
| `$events->listen()` accepted a string that is neither a class nor a callable, or a malformed array | throws at `listen()`; `[Foo::class, 'staticMethod']` is called statically |
| `new FrankenPhpWorkerRuntime(maxRequests: -1)` meant no limit | throws: `0` means no limit |
| `plumber-mcp --unknown` was read as the bootstrap path; `send_request` took a URI without a leading `/` | both refused with an error |

## Upgrading to 0.5

The database drivers are ready for production: TLS with a verified server certificate, a connect
timeout that custom options keep, and a password nothing can read back. See the
[production checklist](/database/#production-checklist).

| 0.4 | 0.5 |
| --- | --- |
| `$driver->password` (`MySql`, `Postgres`) | not readable: held in a `SensitiveParameterValue` |
| `$driver->options` defaults to `[PDO::ATTR_TIMEOUT => 10]`; passing `options` dropped the timeout | defaults to `[]`; the 10-second timeout applies unless `options` sets one. `$driver->attributes` is what PDO gets |
| no TLS settings | `DB_SSL_CA` / `sslCa:` (MySQL); `DB_SSL_CA` / `sslRootCert:` alone verify the server and its host name (`verify-full`), `DB_SSLMODE` / `sslMode:` choose another mode (PostgreSQL) |
| a query after a lost connection inside `transaction()` / `lock()` reconnected (fixed in 0.4.1) | fails on the dead connection until the work returns |

## Upgrading to 0.4

Events left core for [`plumberphp/events`](/events/); core gained `$app->extend()`.

| 0.3 | 0.4 |
| --- | --- |
| events built in | `composer require plumberphp/events` |
| `Plumber\Event\EventDispatcher`, `ListenerProvider` | `Plumber\Events\EventDispatcher`, `ListenerProvider` |
| `$app->listen(Event::class, Listener::class)` | `$app->extend($events = new Events());` once, then `$events->listen(Event::class, Listener::class)` |
| `EventDispatcherInterface` bound by `new App()` | bound by the `Events` extension; without it, unbound |

## Upgrading to plumberphp/*

0.3 renamed the packages and the namespace; the API is unchanged.

| Before | Now |
| --- | --- |
| `nandordudas/plumber-php` | `plumberphp/core` |
| `nandordudas/plumber-database` | `plumberphp/database` |
| `nandordudas/plumber-frankenphp` | `plumberphp/frankenphp` |
| `nandordudas/plumber-mcp` | `plumberphp/mcp` |
| `NandorDudas\Plumber\…` | `Plumber\…` |

```sh
composer remove nandordudas/plumber-php nandordudas/plumber-database nandordudas/plumber-frankenphp
composer require plumberphp/core plumberphp/database plumberphp/frankenphp
grep -rl 'NandorDudas\\Plumber\\' src bootstrap.php public | xargs perl -pi -e 's/NandorDudas\\Plumber\\/Plumber\\/g'
```

The Result library moved too: `nandordudas/result-php` is now `plumberphp/result-php` (^2.0) and its namespace
`NandorDudas\Result` is `Plumber\Result`.

```sh
composer remove nandordudas/result-php
composer require plumberphp/result-php:^2.0
grep -rl 'NandorDudas\\Result\\' src bootstrap.php public | xargs perl -pi -e 's/NandorDudas\\Result\\/Plumber\\Result\\/g'
```

For 0.1 to 0.2 (database and the worker runtime leaving core), see the
[0.2 docs](https://github.com/plumberphp/plumber/blob/v0.2.1/docs/guide/packages.md#upgrading-from-0-1).

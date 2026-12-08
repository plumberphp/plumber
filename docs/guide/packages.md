---
description: "Core and its packages, extension points, writing a package, upgrading from 0.1."
---

# Packages

Core is the HTTP framework and nothing else: routing, middleware, the container, events, logging and the
PSR-7 messages, on PHP 8.5 with `ext-uri`. Anything that needs a PHP extension, a server or a dependency
of its own ships as a package you add when you need it.

| Package | Adds | Requires |
| --- | --- | --- |
| [`nandordudas/plumber-php`](https://packagist.org/packages/nandordudas/plumber-php) | the framework | PHP 8.5, `ext-uri`, PSR interfaces, result-php |
| [`nandordudas/plumber-database`](https://packagist.org/packages/nandordudas/plumber-database) | [Database](./database): `Result`-based PDO layer, MySQL, PostgreSQL and SQLite drivers | `ext-pdo`, result-php (not core) |
| [`nandordudas/plumber-frankenphp`](https://packagist.org/packages/nandordudas/plumber-frankenphp) | [`FrankenPhpWorkerRuntime`](./runtimes): boot once, serve many | core `^0.2` |
| [`nandordudas/plumber-mcp`](https://packagist.org/packages/nandordudas/plumber-mcp) | [MCP server](./ai-agents#mcp-server) for coding agents: routes, container, requests of the running app | core `^0.2`, `mcp/sdk` (dev only) |

```sh
composer require nandordudas/plumber-php nandordudas/plumber-database nandordudas/plumber-frankenphp
composer require --dev nandordudas/plumber-mcp
```

<ArchifyDiagram name="packages" title="Core, the packages, and where yours plug in" :height="640" />

## Extension points

Every seam is an interface, so a package of yours plugs in the same way the first-party ones do:

| To add | Implement | Register |
| --- | --- | --- |
| a database server | `Database\Contract\DriverInterface` (plumber-database) | `new Database(new YourDriver(...))` in the container |
| a server runtime | `Runtime\Contract\RuntimeInterface`, around `LastResort` | your entry script: `new YourRuntime()->run($app)` |
| request handling | PSR-15 `MiddlewareInterface` | `$app->middleware(...)`, a group or a route |
| a service | any class; PSR-11 bindings for interfaces | `$container->set(...)` |
| a reaction to an event | a listener class or closure | `$app->listen(Event::class, Listener::class)` |

See [your own driver](./database#your-own-driver) and [your own runtime](./runtimes#your-own-runtime)
for complete examples.

## Writing a package

The first-party packages are small templates to copy: [plumber-database](https://github.com/nandordudas/plumber-database)
and [plumber-frankenphp](https://github.com/nandordudas/plumber-frankenphp).

- **Depend on the narrowest thing.** plumber-database doesn't require core at all; plumber-frankenphp
  requires core because it implements `RuntimeInterface`. Interfaces and the public classes below are
  safe to build on; anything marked `@internal` is not.
- **Own your namespace.** `Vendor\Plumber\YourThing`, not a sub-namespace of core's modules.
- **Keep core's rules.** Expected failures are `Result` errors, defects throw; one type per file; the
  same Mago and Pest setup, with `composer check` in CI.

| Public building block | For |
| --- | --- |
| `Runtime\LastResort` | a runtime's per-request guard: logs what escapes the app, answers 500 |
| `Runtime\SapiEmitter` | sending a PSR-7 response through the SAPI |
| `Http\ServerRequestCreator` | building the request from the superglobals, lenient with client input |
| `Http\Factory\HttpFactory` | all six PSR-17 factories |

## Upgrading from 0.1

0.2 moved the database layer and the worker runtime out of core.

| 0.1 | 0.2 |
| --- | --- |
| part of `nandordudas/plumber-php` | `composer require nandordudas/plumber-database` (same `NandorDudas\Plumber\Database` namespace) |
| `new Database(DatabaseConfig::mysqlFromEnvironment()->unwrap())` | `new Database(MySql::fromEnvironment()->unwrap())`; the error is now `MissingSetting\|InvalidSetting` |
| `DatabaseConfig::sqliteInMemory()` | `new Sqlite()` |
| `new DatabaseConfig($dsn, ...)` | a driver: `MySql`, `Postgres`, `Sqlite`, or your own `DriverInterface` |
| `NandorDudas\Plumber\Runtime\FrankenPhpWorkerRuntime` | `composer require nandordudas/plumber-frankenphp`, then `NandorDudas\Plumber\FrankenPhp\FrankenPhpWorkerRuntime` |
| `Runtime\Internal\LastResort` (internal) | `Runtime\LastResort`, public |

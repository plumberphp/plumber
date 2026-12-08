---
description: "Core and its packages, the monorepo they live in, extension points, writing a package, upgrading to plumberphp/*."
---

# Packages

Core is the HTTP framework and nothing else: routing, middleware, the container, logging and the
PSR-7 messages, on PHP 8.5 with `ext-uri`. Anything that needs a PHP extension, a server or a dependency
of its own ships as a package you add when you need it.

| Package | Adds | Requires |
| --- | --- | --- |
| [`plumberphp/core`](https://packagist.org/packages/plumberphp/core) | the framework | PHP 8.5, `ext-uri`, PSR interfaces, result-php |
| [`plumberphp/database`](https://packagist.org/packages/plumberphp/database) | [Database](/database/): `Result`-based PDO layer, MySQL, PostgreSQL and SQLite drivers | `ext-pdo`, result-php (not core) |
| [`plumberphp/events`](https://packagist.org/packages/plumberphp/events) | [Events](/events/): PSR-14 dispatcher and listener provider, listeners from the container | core `^0.5`, `psr/event-dispatcher` |
| [`plumberphp/frankenphp`](https://packagist.org/packages/plumberphp/frankenphp) | [`FrankenPhpWorkerRuntime`](/frankenphp/): boot once, serve many | core `^0.5` |
| [`plumberphp/mcp`](https://packagist.org/packages/plumberphp/mcp) | [MCP server](/mcp/) for coding agents: routes, container, requests of the running app | core `^0.5`, `mcp/sdk` (dev only) |

```sh
composer require plumberphp/core plumberphp/events plumberphp/database plumberphp/frankenphp
composer require --dev plumberphp/mcp
```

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
them together, and `^0.5` of one works with `^0.5` of the others.

## Writing a package

The first-party packages are small templates to copy: [database](https://github.com/plumberphp/plumber/tree/main/packages/database)
and [frankenphp](https://github.com/plumberphp/plumber/tree/main/packages/frankenphp).

- **Depend on the narrowest thing.** plumberphp/database doesn't require core at all; plumberphp/frankenphp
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

For 0.1 to 0.2 (database and the worker runtime leaving core), see the
[0.2 docs](https://github.com/nandordudas/plumber-php/blob/v0.2.1/docs/guide/packages.md#upgrading-from-0-1).

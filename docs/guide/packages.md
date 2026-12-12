---
description: "Core and its first-party packages, extension points with a worked extension, the monorepo and its single version."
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
| [`plumberphp/rabbitmq`](https://packagist.org/packages/plumberphp/rabbitmq) | [RabbitMQ](/rabbitmq/): jobs with retries and a failed queue, events over a topic exchange | core `^0.7`, `php-amqplib/php-amqplib` |
| [`plumberphp/redis`](https://packagist.org/packages/plumberphp/redis) | [Redis](/redis/): PSR-16 cache, reliable job queue, the Predis client | core `^0.7`, `predis/predis`, `psr/simple-cache` |
| [`plumberphp/codegen`](https://packagist.org/packages/plumberphp/codegen) | [Codegen](/codegen/): one constant per controller method, so `User::store` is `[UserController::class, 'store']` | `php ^8.5`, `plumberphp/result-php` |
| [`plumberphp/frankenphp`](https://packagist.org/packages/plumberphp/frankenphp) | [`FrankenPhpWorkerRuntime`](/frankenphp/): boot once, serve many | core `^0.7` |
| [`plumberphp/mcp`](https://packagist.org/packages/plumberphp/mcp) | [MCP server](/mcp/) for coding agents: routes, container, requests of the running app | core `^0.7`, `mcp/sdk` `^0.10` |

```sh
composer require plumberphp/core plumberphp/events plumberphp/database plumberphp/frankenphp
composer require --dev plumberphp/mcp plumberphp/codegen
```

`plumberphp/mcp` and `plumberphp/codegen` are development tools, not part of the running app, so they go in `require-dev`.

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


Next: [Writing a package](/guide/writing-packages). Moving between versions: [Upgrading](/guide/upgrading).

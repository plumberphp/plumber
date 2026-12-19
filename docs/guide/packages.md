---
description: "What each first-party package adds, how an extension plugs a package into the app, and how to write a package of your own."
---

# Packages

Core is the HTTP framework and nothing else: routing, middleware, the container, logging and the PSR-7 messages.
Anything that needs a PHP extension, a server or a dependency of its own is a **package** you add with Composer. A
package plugs into the app through an **extension**, a class you pass to `$app->extend()` at boot.

| Package | Adds |
| --- | --- |
| [`plumberphp/database`](/database/) | a `Result`-based PDO layer with MySQL, PostgreSQL and SQLite drivers; it doesn't need core |
| [`plumberphp/events`](/events/) | PSR-14 events, with listeners built by the container |
| [`plumberphp/rabbitmq`](/rabbitmq/) | jobs with retries and a failed queue, and events over a topic exchange |
| [`plumberphp/redis`](/redis/) | a PSR-16 cache, a job queue and the Predis client |
| [`plumberphp/frankenphp`](/frankenphp/) | the FrankenPHP worker runtime: boot once, serve many |
| [`plumberphp/codegen`](/codegen/) | handler constants: `User::store` is `[UserController::class, 'store']` |
| [`plumberphp/mcp`](/mcp/) | an MCP server that lets a coding agent inspect and call the running app |

```sh
composer require plumberphp/core plumberphp/database plumberphp/events plumberphp/frankenphp
composer require --dev plumberphp/codegen plumberphp/mcp # tools, not part of the running app
```

All packages share one version and are released together: require each at `^1.0`.
[Versioning](/reference/versioning) says what 1.x promises.

<ArchifyDiagram name="packages" title="Core, the packages, and where yours plug in" :height="640" />

## Extensions

An extension implements `Plumber\Contract\ExtensionInterface`: one method, `register(App $app)`, which
`$app->extend()` calls once, at boot. It binds the package's services with [`fallback()`](/guide/container), which
skips an id the app has already bound: to replace a default, **bind yours before `extend()`**. It may add middleware
and routes too:

```php
use Plumber\{App, Contract\ExtensionInterface};

final readonly class HealthExtension implements ExtensionInterface
{
    public function register(App $app): void
    {
        $app->container->fallback([
            HealthCheck::class => static fn(): HealthCheck => new AlwaysUp(),
        ]);
        $app->get('/health', static fn(HealthCheck $check): array => ['ok' => $check->ok()]);
    }
}

$app->extend(new HealthExtension()); // GET /health answers {"ok":true}
```

`HealthCheck` is the package's interface and `AlwaysUp` its default. Nothing is registered per request, so the
extension is safe in [worker mode](/guide/worker-mode).

## Writing a package

[events](https://github.com/plumberphp/plumber/tree/main/packages/events) (an extension) and
[frankenphp](https://github.com/plumberphp/plumber/tree/main/packages/frankenphp) (a runtime) are small templates to
copy.

- **Depend on the narrowest thing.** database doesn't require core; frankenphp does, because it implements
  `RuntimeInterface`. Build on interfaces and public classes, never on an `Internal\` namespace or `@internal`.
- **Own your namespace**: `Acme\Health\`, not `Plumber\`, which belongs to the first-party packages.
- **Keep core's rules**: an expected failure is an `Err`, a defect throws, one type per file.
- **Require** PHP `^8.5` and `plumberphp/core` `^1.0`, or `^1.N` when you use something added in 1.N.

Every seam is an interface:

| To add | Implement |
| --- | --- |
| a database server | `Database\Contract\DriverInterface` ([your own driver](/database/#your-own-driver)) |
| a server runtime | `Runtime\Contract\RuntimeInterface` ([writing a runtime](/guide/architecture#writing-a-runtime)) |
| request handling | PSR-15 `MiddlewareInterface` |
| a job for the [Redis](/redis/) or [RabbitMQ](/rabbitmq/) queue | `Contract\JobInterface` |

A runtime builds on `Runtime\LastResort` (logs what escapes the app, answers 500), `Runtime\SapiEmitter`,
`Http\ServerRequestCreator` and `Http\Factory\HttpFactory` (all six PSR-17 factories).

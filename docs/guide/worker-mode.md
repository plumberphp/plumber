---
description: "What changes when the app boots once and serves many requests: per-request state in a shared service, and splitting boot from serving so each runtime gets its own entry script."
---

# Worker mode: the pitfall and the boot split

## The pitfall

In classic mode every request boots the app from scratch. In a FrankenPHP worker the app boots once and serves
many requests, so a service registered with `set()` lives across requests. State that belongs to one request
must not be stored in it.

This middleware stores the caller in a shared service, and only when a header is present:

```php
use Plumber\{App, Container\Container};
use Psr\{Http\Message\ServerRequestInterface as Request, Http\Server\RequestHandlerInterface as Handler};

final class CurrentUser
{
    public ?string $name = null;
}

$container = new Container();
$container->set(CurrentUser::class, static fn(): CurrentUser => new CurrentUser());

$app = new App($container);
$app->middleware(static function (Request $request, Handler $next) use ($container) {
    $name = $request->getHeaderLine('X-User');
    if ($name !== '') {
        $container->get(CurrentUser::class)->name = $name; // never cleared
    }

    return $next->handle($request);
});
$app->get('/me', static fn(CurrentUser $user): array => ['user' => $user->name]);
```

```
GET /me  X-User: ann   200 {"user":"ann"}
GET /me                200 {"user":"ann"}   <- an anonymous request, answered as ann
```

Under `php -S` or php-fpm this looks fine, because nothing survives the request. In a worker, a later request
can be served as the previous caller. Keep per-request data on the request instead:

```php
$app = new App();
$app->middleware(static function (Request $request, Handler $next) {
    $name = $request->getHeaderLine('X-User');

    return $next->handle($request->withAttribute('user', $name === '' ? null : $name));
});
$app->get('/me', static fn(Request $request): array => ['user' => $request->getAttribute('user')]);
```

```
GET /me  X-User: ann   200 {"user":"ann"}
GET /me                200 {"user":null}
```

A test finds this class of bug: send two requests to the same `$app` with `$app->handle()`
([how](/guide/recipes/requests#send-a-request-without-a-server)) and compare. See [Runtimes](/guide/runtimes) and the
[FrankenPHP worker runtime](/frankenphp/) for what else lives across requests. A database connection keeps its
session state too (`SET`s, temporary tables): `Database::reset()` clears most of it between requests, and the
[per-driver table](/database/production#resetting-between-requests) lists what it leaves.

## Split boot from serving

For worker mode, keep the composition root (container bindings, middleware, routes) in one file that
returns the app, and give each runtime its own small entry script:

::: code-group

```php [bootstrap.php]
<?php

declare(strict_types=1);

use Plumber\{App, Container\Container, Middleware\JsonBodyParser};

require __DIR__ . '/vendor/autoload.php';

// ClockInterface, SystemClock, RequestId and the controllers are the app's own.
$container = new Container();
$container->set(ClockInterface::class, static fn(): ClockInterface => new SystemClock());

$app = new App($container, debug: filter_var(getenv('APP_DEBUG'), FILTER_VALIDATE_BOOL));
$app->middleware(RequestId::class, JsonBodyParser::class);
$app->controllers(HomeController::class, UserController::class);

return $app;
```

```php [public/index.php]
<?php

declare(strict_types=1);

use Plumber\Runtime\SapiRuntime;

$app = require dirname(__DIR__) . '/bootstrap.php';

new SapiRuntime()->run($app);
```

```php [worker.php]
<?php

declare(strict_types=1);

use Plumber\FrankenPhp\FrankenPhpWorkerRuntime; // composer require plumberphp/frankenphp

$app = require __DIR__ . '/bootstrap.php';

new FrankenPhpWorkerRuntime(maxRequests: 10_000)->run($app); // restart the worker every 10k requests; 0 = never
```

:::

That is exactly how the [example app](https://github.com/plumberphp/plumber/tree/main/examples/app) is laid out.
Running `php worker.php` yourself throws a `LogicException` that points you to `SapiRuntime`.

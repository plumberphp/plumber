---
description: "Install Plumber PHP, write the first routes, and tour a complete example project."
---

# Getting started

Plumber PHP is a framework for JSON APIs and CLI-adjacent services: no views, no sessions, no ORM. It needs
**PHP 8.5** with the `uri` extension (`plumberphp/database` also needs `pdo`).

## Install

Install it from [Packagist](https://packagist.org/packages/plumberphp/core):

```sh
composer require plumberphp/core
```

Or clone the repository and run the bundled example with Docker, see [Docker](/guide/docker).

## A first app

```php
<?php // public/index.php

declare(strict_types=1);

use Plumber\App;
use Plumber\Container\Container;
use Plumber\Middleware\JsonBodyParser;
use Plumber\Runtime\SapiRuntime;
use Psr\Http\Message\ServerRequestInterface;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = new App(new Container(), debug: filter_var(getenv('APP_DEBUG'), FILTER_VALIDATE_BOOL));

$app->middleware(JsonBodyParser::class);

$app->get('/up', static fn(): array => ['status' => 'ok']);
$app->get('/hello/{name?}', static fn(string $name = 'world'): array => ['message' => "Hello, {$name}!"]);
$app->post('/echo', static fn(ServerRequestInterface $request): array => (array) $request->getParsedBody());

new SapiRuntime()->run($app);
```

Serve it with any SAPI:

```sh
php -S localhost:8080 -t public
curl -s localhost:8080/hello/you            # {"message":"Hello, you!"}
curl -s -X POST localhost:8080/echo \
  -H 'Content-Type: application/json' -d '{"a":1}'   # {"a":1}
```

## Split boot from serving

For worker mode, keep the composition root (container bindings, middleware, routes) in one file that
returns the app, and give each runtime its own small entry script:

::: code-group

```php [bootstrap.php]
<?php

declare(strict_types=1);

use Plumber\App;
use Plumber\Container\Container;
use Plumber\Middleware\JsonBodyParser;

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

That is exactly how the [example app](https://github.com/plumberphp/plumber/tree/main/example) is laid out.

## A complete project

The repository's example is a whole deployable API: the app, both entry scripts, the Docker image, the
Compose files and the database schema. Pick a file to read it; every file shown is the real one from
the repository, read when the docs are built.

<ProjectTree />

`docker compose up` runs it on `http://127.0.0.1:8080` in classic mode; the production target serves
the same app from `example/worker.php` (see [Docker](/guide/docker)).

## Next

- [Routing](/guide/routing): paths, constraints, groups, attribute routes
- [Handlers and responses](/guide/handlers): what a handler receives and may return
- [Runtimes](/guide/runtimes): classic versus worker mode
- [Deployment](/guide/deployment): a SQLite app on Fly.io, from `fly launch` to backups
- [Events](/events/): side effects as PSR-14 events and listeners (`plumberphp/events`)
- [Examples](/guide/examples): small recipes for auth, CORS, validation, caching, uploads

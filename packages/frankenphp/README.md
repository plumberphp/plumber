# plumber-frankenphp

[![Tests](https://github.com/plumberphp/plumber/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/plumberphp/plumber/actions/workflows/tests.yml)
[![Latest version](https://img.shields.io/packagist/v/plumberphp/frankenphp)](https://packagist.org/packages/plumberphp/frankenphp)
[![Total downloads](https://img.shields.io/packagist/dt/plumberphp/frankenphp)](https://packagist.org/packages/plumberphp/frankenphp/stats)
[![PHP version](https://img.shields.io/packagist/dependency-v/plumberphp/frankenphp/php)](https://packagist.org/packages/plumberphp/frankenphp)
[![License](https://img.shields.io/packagist/l/plumberphp/frankenphp)](LICENSE)

[FrankenPHP](https://frankenphp.dev) worker runtime for [Plumber PHP](https://github.com/plumberphp/plumber):
the app boots once per worker and serves requests in a loop.

```bash
composer require plumberphp/frankenphp
```

It needs PHP 8.5, `plumberphp/core` and [FrankenPHP](https://frankenphp.dev) running the app in worker mode.

```php
// worker.php, the script FrankenPHP runs as a worker
use Plumber\App;
use Plumber\FrankenPhp\FrankenPhpWorkerRuntime;

/** @var App $app */
$app = require __DIR__ . '/bootstrap.php';

$app->run(new FrankenPhpWorkerRuntime(maxRequests: 10_000)); // restart the worker every 10k requests; 0 = never
```

A **worker** is a PHP process FrankenPHP starts once and keeps alive: `bootstrap.php` runs one time, then the
loop serves request after request from the same memory. Per request the runtime builds a PSR-7 request from the
superglobals FrankenPHP resets, passes it to the app, sends the response and runs `gc_collect_cycles()`.

- A handler or middleware that throws is answered by the app with `500 {"error":"Internal Server Error"}` and
  logged. A failure outside the app (the pipeline can't be built, sending the response fails) goes to the app's
  logger, which `$app->run()` passes, and is answered with a bare 500 by core's `LastResort`, unless the headers
  are already sent. Either
  way the worker keeps serving.
- `maxRequests` restarts the worker after that many requests, as a safety net against slow leaks; `0` (the
  default) runs until FrankenPHP stops it. A negative number throws `InvalidArgumentException`.
- `run()` outside a FrankenPHP worker (php-fpm, the CLI) throws a `LogicException`; use core's `SapiRuntime`
  there.
- Everything built in `bootstrap.php` lives across requests: keep request data on the request
  (`$request->withAttribute(…)`), never in a service, a middleware property or a static.

The Caddy config, the pitfalls with examples, and a test that catches them without FrankenPHP:
[Plumber PHP → FrankenPHP worker](https://plumberphp.dev/frankenphp/). Classic versus worker mode:
[Runtimes](https://plumberphp.dev/guide/runtimes).

## Development

Development happens in the monorepo: clone [plumberphp/plumber](https://github.com/plumberphp/plumber) and run
`composer check` (validate, format, lint, analyze, test) from its root.

MIT licensed.

This is a read-only split of [plumberphp/plumber](https://github.com/plumberphp/plumber) (`packages/frankenphp`).
Issues and pull requests go there.

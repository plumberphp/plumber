# plumber-frankenphp

[FrankenPHP](https://frankenphp.dev) worker runtime for [Plumber PHP](https://github.com/plumberphp/plumber):
the app boots once per worker and serves requests in a loop.

```bash
composer require plumberphp/frankenphp
```

```php
// worker.php, the script FrankenPHP runs as a worker
use Plumber\FrankenPhp\FrankenPhpWorkerRuntime;

$app = require __DIR__ . '/bootstrap.php';

new FrankenPhpWorkerRuntime(maxRequests: 10_000)->run($app); // restart the worker every 10k requests; 0 = never
```

Each request is built from the superglobals FrankenPHP resets for it, handled, emitted, and followed by a
garbage collection. One failing request is logged and answered with a 500 (core's `LastResort`); the worker
keeps serving.

Documentation: [Plumber PHP → FrankenPHP worker](https://plumberphp.dev/frankenphp/), and [Runtimes](https://plumberphp.dev/guide/runtimes) for classic versus worker mode.

## Development

```bash
composer install
composer check   # validate, format, lint, analyze, test
```

MIT licensed.

This is a read-only split of [plumberphp/plumber](https://github.com/plumberphp/plumber) (`packages/frankenphp`).
Issues and pull requests go there.

# plumber-frankenphp

[FrankenPHP](https://frankenphp.dev) worker runtime for [plumber-php](https://github.com/nandordudas/plumber-php):
the app boots once per worker and serves requests in a loop.

```bash
composer require nandordudas/plumber-frankenphp
```

```php
// worker.php, the script FrankenPHP runs as a worker
use NandorDudas\Plumber\FrankenPhp\FrankenPhpWorkerRuntime;

$app = require __DIR__ . '/bootstrap.php';

new FrankenPhpWorkerRuntime(maxRequests: 10_000)->run($app); // restart the worker every 10k requests; 0 = never
```

Each request is built from the superglobals FrankenPHP resets for it, handled, emitted, and followed by a
garbage collection. One failing request is logged and answered with a 500 (core's `LastResort`); the worker
keeps serving.

Documentation: [plumber-php → Runtimes](https://nandordudas.github.io/plumber-php/guide/runtimes).

## Development

```bash
composer install
composer check   # validate, format, lint, analyze, test
```

MIT licensed.

<?php

declare(strict_types=1);

use Plumber\App;
use Plumber\FrankenPhp\FrankenPhpWorkerRuntime;

// FrankenPHP worker entry: loaded once per worker (see docker/caddy/worker.caddyfile), never by a browser.
/** @var App $app */
$app = require __DIR__ . '/bootstrap.php';
$app->run(new FrankenPhpWorkerRuntime(maxRequests: 10_000)); // restart the worker every 10k requests; 0 = never

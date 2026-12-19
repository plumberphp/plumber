<?php

declare(strict_types=1);

use Plumber\App;
use Plumber\FrankenPhp\FrankenPhpWorkerRuntime;

// FrankenPHP worker entry (docker/caddy/worker.caddyfile): boots the app once, then serves many requests.
/** @var App $app */
$app = require __DIR__ . '/bootstrap.php';
$app->run(new FrankenPhpWorkerRuntime(maxRequests: 10_000)); // restart the worker every 10k requests; 0 = never

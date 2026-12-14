<?php

declare(strict_types=1);

use Plumber\{App, FrankenPhp\FrankenPhpWorkerRuntime};
use Psr\Log\LoggerInterface as Logger;

// FrankenPHP worker entry: loaded once per worker (see docker/caddy/worker.caddyfile), never by a browser.
/** @var App $app */
$app = require __DIR__ . '/bootstrap.php';

// PHP warnings, deprecations and fatal errors go to the logger too (see /guide/error-handling).
$app->handlePhpErrors();

$logger = $app->container->make(Logger::class);

new FrankenPhpWorkerRuntime(maxRequests: 10_000, logger: $logger)->run($app); // restart the worker every 10k requests; 0 = never

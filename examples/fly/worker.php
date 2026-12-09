<?php

declare(strict_types=1);

use Plumber\FrankenPhp\FrankenPhpWorkerRuntime;
use Psr\Http\Server\RequestHandlerInterface;

// FrankenPHP worker entry (docker/caddy/worker.caddyfile): boots the app once, then serves many requests.
/** @var RequestHandlerInterface $app */
$app = require __DIR__ . '/bootstrap.php';

new FrankenPhpWorkerRuntime(maxRequests: 10_000)->run($app); // restart the worker every 10k requests; 0 = never

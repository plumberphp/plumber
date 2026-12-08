<?php

declare(strict_types=1);

use NandorDudas\Plumber\FrankenPhp\FrankenPhpWorkerRuntime;
use Psr\Http\Server\RequestHandlerInterface;

// FrankenPHP worker entry: loaded once per worker (see docker/caddy/worker.caddyfile), never by a browser.
/** @var RequestHandlerInterface $app */
$app = require __DIR__ . '/bootstrap.php';

new FrankenPhpWorkerRuntime()->run($app);

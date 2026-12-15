<?php

declare(strict_types=1);

use Plumber\Runtime\SapiRuntime as Runtime;
use Psr\Http\Server\RequestHandlerInterface as Handler;

// Classic entry, one boot per request: `php -S 127.0.0.1:8080 -t public` without Docker.
/** @var Handler $app */
$app = require dirname(__DIR__) . '/bootstrap.php';

new Runtime()->run($app);

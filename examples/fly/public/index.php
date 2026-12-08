<?php

declare(strict_types=1);

use Plumber\Runtime\SapiRuntime;
use Psr\Http\Server\RequestHandlerInterface;

// Classic entry, one boot per request: `php -S 127.0.0.1:8080 -t public` without Docker.
/** @var RequestHandlerInterface $app */
$app = require dirname(__DIR__) . '/bootstrap.php';

new SapiRuntime()->run($app);

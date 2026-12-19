<?php

declare(strict_types=1);

use Plumber\App;

// Classic entry, one boot per request: `php -S 127.0.0.1:8080 -t public` without Docker.
/** @var App $app */
$app = require dirname(__DIR__) . '/bootstrap.php';
$app->run();

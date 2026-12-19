<?php

declare(strict_types=1);

use Plumber\App;

// Classic entry, one boot per request (php-fpm, `php -S`, FrankenPHP without a worker).
/** @var App $app */
$app = require dirname(__DIR__) . '/bootstrap.php';
$app->run(); // PHP warnings, deprecations and fatal errors go to the logger too (see /guide/error-handling)

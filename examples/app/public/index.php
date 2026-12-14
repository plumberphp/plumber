<?php

declare(strict_types=1);

use Plumber\{App, Runtime\SapiRuntime as Runtime};
use Psr\Log\LoggerInterface as Logger;

/** @var App $app */
$app = require dirname(__DIR__) . '/bootstrap.php';

// PHP warnings, deprecations and fatal errors go to the logger too (see /guide/error-handling).
$app->handlePhpErrors();

$logger = $app->container->make(Logger::class);

new Runtime(logger: $logger)->run($app);

<?php

declare(strict_types=1);

use NandorDudas\Plumber\Runtime\SapiRuntime;
use Psr\Http\Server\RequestHandlerInterface;

/** @var RequestHandlerInterface $app */
$app = require dirname(__DIR__) . '/bootstrap.php';

new SapiRuntime()->run($app);

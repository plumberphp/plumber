<?php

declare(strict_types=1);

// Builds the request from the CGI environment (php-cgi) and prints its method, a newline, then its body.
use Plumber\Http\ServerRequestCreator;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$request = new ServerRequestCreator()->fromGlobals();

echo $request->getMethod(), "\n", $request->getBody();

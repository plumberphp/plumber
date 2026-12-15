<?php

declare(strict_types=1);

use Marketplace\DriverFromEnvironment;

require dirname(__DIR__) . '/vendor/autoload.php';

// Applies database/schema/<DB_DRIVER>.sql. Runs on every start (docker/entrypoint.d): every statement is safe to
// run again.
$driver = DriverFromEnvironment::make(); // refuses a DB_DRIVER other than sqlite, mysql or pgsql
$name = (string) getenv('DB_DRIVER');
$name = $name === '' ? 'sqlite' : $name;
$driver->connect()->exec((string) file_get_contents(dirname(__DIR__) . "/database/schema/{$name}.sql"));
echo "Schema applied ({$name}).\n";

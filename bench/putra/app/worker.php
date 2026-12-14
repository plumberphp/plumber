<?php

/**
 * FrankenPHP worker, the same for the three frameworks: one database connection and one app per worker, built once.
 * The connection is per worker, never shared between threads; a request never sees another request's state.
 */

declare(strict_types=1);

require '/compare/vendor/autoload.php';
require __DIR__ . '/users.php';

$framework = (string) $_SERVER['APP_FRAMEWORK'];
$adapter = require __DIR__ . "/{$framework}.php";
$app = $adapter['build'](new Users(Users::connect(), "{$framework}_app"));

$handle = static function () use ($adapter, $app): void {
    $adapter['run']($app);
};

// Recycled after MAX_REQUESTS, as a production worker would be: a slow leak shows as a sawtooth in memory.
$max = (int) ($_SERVER['MAX_REQUESTS'] ?? 0);
for ($served = 0; frankenphp_handle_request($handle); $served++) {
    if ($max > 0 && $served + 1 >= $max) {
        break;
    }
}

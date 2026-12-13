<?php

/**
 * The PHP files one request loads: framework, PSR interfaces and helpers, not the autoloader. Under php-fpm every
 * request loads them again (opcache makes that cheaper, not free).
 *
 *   php bench/compare/files.php <plumber|slim|flight> <scenario>
 */

declare(strict_types=1);

use Bench\Scenarios;

require __DIR__ . '/vendor/autoload.php';

[, $fw, $scenario] = $argv + [null, null, null];
$spec = Scenarios::all()[$scenario] ?? exit(2);
$_SERVER = [
    'REQUEST_METHOD' => $spec['method'],
    'REQUEST_URI' => $spec['uri'],
] + json_decode((string) file_get_contents(__DIR__ . '/fixtures/server.json'), true, flags: JSON_THROW_ON_ERROR);

$before = count(get_included_files());
$adapter = require __DIR__ . "/apps/{$fw}.php";
ob_start();
$adapter['run']($adapter['build']($scenario));
ob_end_clean();

echo json_encode(['files' => count(get_included_files()) - $before - 1], JSON_THROW_ON_ERROR), "\n";

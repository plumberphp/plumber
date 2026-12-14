<?php

/**
 * opcache.preload of the tuned runs: at server start, load the classes of the app BENCH_FW names (its packages, found
 * through composer's installed.json, and its Bench\ files), so they are compiled and linked once for every thread and
 * every request, in worker and in classic mode alike. Nothing here runs per request.
 */

declare(strict_types=1);

$fw = getenv('BENCH_FW');
$roots = [
    'plumber' => ['plumberphp/core', 'plumberphp/frankenphp'],
    'slim' => ['slim/slim', 'nyholm/psr7', 'nyholm/psr7-server', 'php-di/php-di'],
    'flight' => ['flightphp/core', 'php-di/php-di'],
][$fw] ?? null;
if ($roots === null) {
    return; // raw, or nothing to preload
}

$app = dirname(__DIR__);
require $app . '/vendor/autoload.php';

// The packages the app needs: its roots and everything they require, as composer installed them.
$installed = [];
foreach (json_decode((string) file_get_contents($app . '/vendor/composer/installed.json'), true)['packages'] as $package) {
    $installed[$package['name']] = $package;
}

$dirs = [];
for ($queue = $roots; $queue !== []; ) {
    $name = array_pop($queue);
    if (isset($dirs[$name]) || !isset($installed[$name])) {
        continue; // php, ext-*, or already seen
    }

    $dirs[$name] = realpath($app . '/vendor/composer/' . $installed[$name]['install-path']) . '/';
    array_push($queue, ...array_keys($installed[$name]['require'] ?? []));
}

// Bench\ classes: the ones every app shares, and the app's own.
$bench = ['Greeter', 'Items', 'Scenarios', 'Stats', ...match ($fw) {
    'plumber' => ['PlumberController'],
    'slim' => ['SlimController'],
    'flight' => ['FlightController', 'FlightHeader'],
}];
foreach ($bench as $class) {
    $dirs["Bench\\{$class}"] = realpath($app . "/src/{$class}.php");
}

// Classes whose parent or interface is an optional dependency nobody installed: loading one is fatal. Prefixes.
$optional = ['Nyholm\\Psr7\\Factory\\HttplugFactory', 'flight\\commands\\'];

$files = array_values($dirs);
$map = require $app . '/vendor/composer/autoload_classmap.php';
foreach ($map as $class => $file) {
    $path = realpath($file);
    if (array_any($optional, static fn(string $p): bool => str_starts_with($class, $p)) || $path === false || !array_any($files, static fn(string $f): bool => $path === $f || str_starts_with($path, $f))) {
        continue;
    }

    // Autoloading declares the class with its parents and interfaces, so it is linked, not merely compiled.
    class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class);
}

opcache_compile_file($app . '/apps/' . $fw . '.php');

<?php

/**
 * A whole request in-process: globals → ServerRequest → middleware → routing → handler → JSON → emitter.
 * "worker" reuses one booted app (FrankenPHP worker mode); "classic" boots the app for every request (php-fpm).
 *
 *   php -d opcache.enable_cli=1 bench/dispatch.php
 */

declare(strict_types=1);

use NandorDudas\Plumber\App;
use NandorDudas\Plumber\Runtime\SapiRuntime;

require __DIR__ . '/../vendor/autoload.php';

$boot = static function (): App {
    $app = new App();
    for ($i = 0; $i < 20; $i++) {
        $app->get("/static/{$i}", static fn(): array => ['i' => $i]);
    }

    $app->get('/hello', static fn(): array => ['message' => 'Hello, world!']);
    $app->get('/users/{id:\d+}', static fn(int $id): array => ['id' => $id]);

    return $app;
};

$runtime = new SapiRuntime();
$iterations = 50_000;

// Nothing may reach stdout before the emitter runs (headers_sent() would refuse), so rows print at the end.
$rows = [sprintf("%-8s %-12s %10s %9s", 'mode', 'path', 'req/s', 'µs/req')];
foreach (['worker', 'classic'] as $mode) {
    foreach (['/hello', '/users/42', '/static/19', '/nope'] as $path) {
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => $path,
            'HTTP_HOST' => 'localhost',
            'SERVER_PORT' => '80',
            'HTTP_ACCEPT' => 'application/json',
        ];
        $app = $boot();
        $run = static function () use ($mode, $app, $boot, $runtime): void {
            ob_start();
            $runtime->run($mode === 'worker' ? $app : $boot());
            ob_end_clean();
        };

        for ($i = 0; $i < 500; $i++) {
            $run();
        }

        $start = hrtime(true);
        for ($i = 0; $i < $iterations; $i++) {
            $run();
        }

        $ns = (hrtime(true) - $start) / $iterations;
        $rows[] = sprintf("%-8s %-12s %10.0f %9.2f", $mode, $path, 1e9 / $ns, $ns / 1e3);
    }
}

echo implode("\n", $rows), "\n";

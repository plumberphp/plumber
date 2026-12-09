<?php

/**
 * A whole request in-process: globals → ServerRequest → middleware → routing → handler → JSON → emitter.
 * "worker" reuses one booted app (FrankenPHP worker mode); "classic" boots the app for every request (php-fpm).
 *
 *   php -d opcache.enable_cli=1 bench/dispatch.php [--json]
 *
 * Each row is the median of five rounds. --json prints the rows for the docs site (see .github/workflows/docs.yml).
 */

declare(strict_types=1);

use Plumber\App;
use Plumber\Runtime\SapiRuntime;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support.php';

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
// What each path must answer: a row that times a 404 or a 500 under a 200 label is worse than no row.
$statuses = ['/hello' => 200, '/users/42' => 200, '/static/19' => 200, '/nope' => 404];

// Nothing may reach stdout before the emitter runs (headers_sent() would refuse), so rows print at the end.
$rows = [];
foreach (['worker', 'classic'] as $mode) {
    foreach ($statuses as $path => $status) {
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => $path,
            'HTTP_HOST' => 'localhost',
            'SERVER_PORT' => '80',
            'HTTP_ACCEPT' => 'application/json',
        ];
        $app = $boot();

        ob_start();
        $runtime->run($app);
        ob_end_clean();
        $answered = http_response_code();
        if ($answered !== $status) {
            fwrite(
                STDERR,
                'bench: GET ' . $path . ' answered ' . var_export($answered, true) . ", expected {$status}\n",
            );
            exit(1);
        }

        $ns = bench_ns(static function () use ($mode, $app, $boot, $runtime): void {
            ob_start();
            $runtime->run($mode === 'worker' ? $app : $boot());
            ob_end_clean();
        }, $iterations);
        $rows[] = ['mode' => $mode, 'path' => $path, 'us' => round($ns / 1e3, 2), 'rps' => (int) round(1e9 / $ns)];
    }
}

if (bench_wants_json()) {
    bench_print_json($rows);
    exit();
}

printf("%-8s %-12s %10s %9s\n", 'mode', 'path', 'req/s', 'µs/req');
foreach ($rows as $row) {
    printf("%-8s %-12s %10d %9.2f\n", $row['mode'], $row['path'], $row['rps'], $row['us']);
}

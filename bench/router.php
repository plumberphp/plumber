<?php

/**
 * Router::match() alone, on growing route tables (one static, one parameter and one deep route per step).
 *
 *   php -d opcache.enable_cli=1 bench/router.php [--json] [steps ...]
 *
 * Each row is the median of five rounds. --json prints the rows for the docs site (see .github/workflows/docs.yml).
 */

declare(strict_types=1);

use Plumber\Http\Enum\Method;
use Plumber\Routing\Router;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support.php';

$steps = array_map(intval(...), array_values(array_filter(array_slice($argv, 1), is_numeric(...)))) ?: [7, 70, 350];
$iterations = 200_000;

$rows = [];
foreach ($steps as $n) {
    $router = new Router();
    for ($i = 0; $i < $n; $i++) {
        $router->get("/static/{$i}", static fn(): null => null);
        $router->get("/gen{$i}/{id:\\d+}", static fn(): null => null);
        $router->get("/api/v1/res{$i}/{id:\\d+}/items/{item}", static fn(): null => null);
    }

    $last = $n - 1;
    $cases = [
        'static' => "/static/{$last}",
        'param-first' => '/gen0/42',
        'param-last' => "/gen{$last}/42",
        'deep-last' => "/api/v1/res{$last}/7/items/abc",
        'no-match' => '/nope/x',
    ];
    foreach ($cases as $case => $path) {
        // A lookup that misses early looks like a speed-up: every case but 'no-match' must find its route.
        if ($router->match(Method::Get, $path)->isOk() !== ($case !== 'no-match')) {
            fwrite(STDERR, "bench: {$case} ({$path}) " . ($case === 'no-match' ? 'matched' : 'did not match') . "\n");
            exit(1);
        }

        $ns = bench_ns(
            static function () use ($router, $path): void {
                (void) $router->match(Method::Get, $path);
            },
            $iterations,
            warmup: 2_000,
        );
        $rows[] = ['routes' => count($router->routes), 'case' => $case, 'us' => round($ns / 1e3, 2)];
    }
}

if (bench_wants_json()) {
    bench_print_json($rows);
    exit();
}

printf("%-7s %-12s %10s\n", 'routes', 'lookup', 'µs/match');
foreach ($rows as $row) {
    printf("%-7d %-12s %10.2f\n", $row['routes'], $row['case'], $row['us']);
}

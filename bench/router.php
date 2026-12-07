<?php

/**
 * Router::match() alone, on growing route tables (one static, one parameter and one deep route per step).
 *
 *   php -d opcache.enable_cli=1 bench/router.php [steps ...]
 */

declare(strict_types=1);

use NandorDudas\Plumber\Http\Enum\Method;
use NandorDudas\Plumber\Routing\Router;

require __DIR__ . '/../vendor/autoload.php';

$steps = array_map(intval(...), array_slice($argv, 1)) ?: [7, 70, 350];
$iterations = 200_000;

printf("%-7s %-22s %10s\n", 'routes', 'lookup', 'µs/match');
foreach ($steps as $n) {
    $router = new Router();
    for ($i = 0; $i < $n; $i++) {
        $router->get("/static/{$i}", static fn(): null => null);
        $router->get("/gen{$i}/{id:\\d+}", static fn(): null => null);
        $router->get("/api/v1/res{$i}/{id:\\d+}/items/{item}", static fn(): null => null);
    }

    $last = $n - 1;
    $cases = [
        'static, registered last' => "/static/{$last}",
        'param, registered first' => '/gen0/42',
        'param, registered last' => "/gen{$last}/42",
        'deep, registered last' => "/api/v1/res{$last}/7/items/abc",
        'no match (404)' => '/nope/x',
    ];

    foreach ($cases as $label => $path) {
        for ($i = 0; $i < 2_000; $i++) {
            (void) $router->match(Method::Get, $path);
        }

        $start = hrtime(true);
        for ($i = 0; $i < $iterations; $i++) {
            (void) $router->match(Method::Get, $path);
        }

        printf("%-7d %-22s %10.2f\n", count($router->routes), $label, (hrtime(true) - $start) / $iterations / 1e3);
    }
}

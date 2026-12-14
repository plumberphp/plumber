<?php

/**
 * Worker entry, the same for all three frameworks: boot the app once, then answer every request the worker
 * receives with the adapter's own "run from globals" step. BENCH_FW and BENCH_SCENARIO pick the app, BENCH_TUNED=1
 * its tuned build (the "best setup" of the framework, see apps/).
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

$adapter = require __DIR__ . '/../apps/' . $_SERVER['BENCH_FW'] . '.php';
$app = $adapter['build']($_SERVER['BENCH_SCENARIO'], getenv('BENCH_TUNED') === '1');
$handle = static function () use ($adapter, $app): void {
    $adapter['run']($app);
};

while (frankenphp_handle_request($handle)) {
    // one request per iteration; the worker is never recycled during a run
}

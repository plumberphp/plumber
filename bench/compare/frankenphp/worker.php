<?php

/**
 * Worker entry, the same for all three frameworks: boot the app once, then answer every request the worker
 * receives with the adapter's own "run from globals" step. BENCH_FW and BENCH_SCENARIO pick the app, BENCH_TUNED=1
 * its tuned build (the "best setup" of the framework, see apps/).
 */

declare(strict_types=1);

use Bench\Stats;

require __DIR__ . '/../vendor/autoload.php';

$adapter = require __DIR__ . '/../apps/' . $_SERVER['BENCH_FW'] . '.php';
$tuned = getenv('BENCH_TUNED') === '1';
$app = $adapter['build']($_SERVER['BENCH_SCENARIO'], $tuned);

// An adapter whose documented worker runtime owns the request loop (Plumber's FrankenPhpWorkerRuntime) runs it in
// its tuned build; the others, and every default build, loop here around their own "run from globals" step.
if ($tuned && isset($adapter['loop'])) {
    $adapter['loop']($app);

    return;
}

$handle = static function () use ($adapter, $app): void {
    if (Stats::requested()) {
        header('Content-Type: application/json');
        echo Stats::snapshot();

        return;
    }

    $adapter['run']($app);
    Stats::record();
};

while (frankenphp_handle_request($handle)) {
    // one request per iteration; the worker is never recycled during a run
}

<?php

/**
 * Classic entry (php-fpm shape): one request, one fresh boot. BENCH_FW and BENCH_SCENARIO pick the app, BENCH_TUNED=1 its tuned build.
 */

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

$adapter = require __DIR__ . '/../../apps/' . $_SERVER['BENCH_FW'] . '.php';
$adapter['run']($adapter['build']($_SERVER['BENCH_SCENARIO'], getenv('BENCH_TUNED') === '1'));

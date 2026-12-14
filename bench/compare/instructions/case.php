<?php

/**
 * One measured run, started under valgrind by run.php: build the app, answer the scenario once (checked, like
 * InprocBench::setUp), then n more requests. The checked one is in every run, so everything that happens once (PHP
 * startup, autoloading, opcache filling, the first request's lazy work) is the same in a run of n = 0 and one of n > 0.
 *
 *   php case.php <fw> <scenario> <worker|classic> <tuned 0|1> <n>
 *
 * worker:  the app is built once and serves the n requests (FrankenPHP worker mode)
 * classic: every request builds the app first (php-fpm, minus loading the classes: they are loaded by the first one)
 */

declare(strict_types=1);

use Bench\Scenarios;

[, $fw, $scenario, $mode, $tuned, $n] = $argv;
$tuned = $tuned === '1';
$n = (int) $n;

require '/app/vendor/autoload.php';

$spec = Scenarios::all()[$scenario];
$_SERVER = [
    'REQUEST_METHOD' => $spec['method'],
    'REQUEST_URI' => $spec['uri'],
] + json_decode((string) file_get_contents('/app/fixtures/server.json'), true, flags: JSON_THROW_ON_ERROR);

$adapter = require "/app/apps/{$fw}.php";
$build = static fn(): object => ($adapter['build'])($scenario, $tuned);
$run = static function (object $app) use ($adapter): void {
    ob_start();
    ($adapter['run'])($app);
    ob_end_clean();
};
// Flight stacks an error and an exception handler per Engine; php-fpm would throw them away with the process.
$reset = static function () use ($fw): void {
    if ($fw === 'flight') {
        restore_error_handler();
        restore_exception_handler();
    }
};

// The answer is checked before anything is counted against a framework: one that fails is not cheap.
$app = $build();
http_response_code(200);
ob_start();
($adapter['run'])($app);
$body = (string) ob_get_clean();
$status = http_response_code();
if ($status !== $spec['status'] || ($spec['json'] !== null && json_decode($body, true) !== $spec['json'])) {
    fwrite(STDERR, "{$fw} {$scenario}: answered {$status} {$body}\n");
    exit(2);
}

if ($mode === 'worker') {
    for ($i = 0; $i < $n; $i++) {
        $run($app);
    }
} else {
    for ($i = 0; $i < $n; $i++) {
        $run($build());
        $reset();
    }
}

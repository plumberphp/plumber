<?php

/**
 * CPU instructions per request, per framework, scenario, mode and setup: the in-process cases of the comparison
 * (InprocBench's adapters, build($scenario, $tuned)) run under valgrind in Linux, which macOS and Docker Desktop's VM
 * (no PMU for `perf stat`) cannot do natively. Instruction counts do not depend on load, heat or the other
 * processes: the same case counted twice differs by a few thousand instructions in a hundred million.
 *
 * Per (framework, scenario, setup) one run with n = 0 (boot, the checked request, exit) and per mode one with n
 * requests; (Ir_n - Ir_0) / n is what one request costs, with PHP's startup, autoloading and opcache filling gone:
 *
 *   worker  - the app is built once: one request
 *   classic - every request builds the app first: boot + one request, the classes already loaded (like InprocBench)
 *
 *   php bench/compare/instructions/run.php [--n=1000] [--repeat=3] [--jobs=4] [--only=<fw or scenario>,…]
 *
 * Writes results/instructions.json (report.php folds it into compare.json). `pnpm bench:instructions` is this.
 */

declare(strict_types=1);

use Bench\Plan;

require __DIR__ . '/../vendor/autoload.php';

const IMAGE = 'plumber-bench-valgrind';

$opts = getopt('', ['n::', 'repeat::', 'jobs::', 'only::']);
$n = (int) ($opts['n'] ?? 1_000);
$repeat = max(1, (int) ($opts['repeat'] ?? 3));
$jobs = max(1, (int) ($opts['jobs'] ?? 4));
$only = isset($opts['only']) ? explode(',', (string) $opts['only']) : null;
$compare = dirname(__DIR__);
$out = $compare . '/results/instructions.json';

// The numbers must describe packages/core as it is: the Composer path repository copies it at install time.
exec('diff -rq ' . escapeshellarg("{$compare}/../../packages/core/src") . ' ' . escapeshellarg("{$compare}/vendor/plumberphp/core/src") . ' 2>&1', $ignored, $differs);
if ($differs !== 0) {
    fwrite(STDERR, "vendor/plumberphp/core is not packages/core: run `composer reinstall plumberphp/core` in bench/compare.\n");
    exit(1);
}

exec('docker image inspect ' . IMAGE . ' >/dev/null 2>&1', $ignored, $missing);
if ($missing !== 0) {
    passthru('docker build -t ' . IMAGE . ' ' . escapeshellarg(__DIR__), $code);
    $code === 0 || exit(1);
}

/**
 * The PHP settings of a setup: the ini file the HTTP runs load, with what valgrind cannot take out. The JIT is off
 * in both: it emits machine code at run time, which valgrind has to re-translate after every change, and where the
 * tracing JIT compiles depends on timing the counts must not. Preloading only moves compile and link work to startup,
 * which the n = 0 run holds as well. opcache.enable_cli=1: the CLI has no opcache otherwise, and every HTTP run has it.
 *
 * @return list<string>
 */
function phpFlags(string $compare, bool $tuned): array
{
    $ini = parse_ini_file($compare . '/frankenphp/' . ($tuned ? 'opcache-tuned.ini' : 'opcache.ini'), false, INI_SCANNER_RAW);
    unset($ini['opcache.jit_buffer_size'], $ini['opcache.preload'], $ini['opcache.preload_user']);
    $ini = ['opcache.enable_cli' => '1', 'opcache.jit' => 'off'] + $ini;

    return array_map(static fn(string $k, string $v): string => '-d ' . escapeshellarg("{$k}={$v}"), array_keys($ini), $ini);
}

function command(string $compare, bool $tuned, string $fw, string $scenario, string $mode, int $n): string
{
    return implode(' ', [
        'docker run --rm --network none',
        '-v ' . escapeshellarg($compare) . ':/app:ro',
        '--entrypoint valgrind ' . IMAGE,
        '--tool=cachegrind --cache-sim=no --cachegrind-out-file=/dev/null',
        'php ' . implode(' ', phpFlags($compare, $tuned)),
        "/app/instructions/case.php {$fw} {$scenario} {$mode} " . (int) $tuned . " {$n}",
        '2>&1',
    ]);
}

/** @return array{ir: int}|array{error: string} */
function parse(string $output, int $code): array
{
    if (preg_match('/I\s+refs:\s+([\d,]+)/', $output, $m) === 1 && $code === 0) {
        return ['ir' => (int) str_replace(',', '', $m[1])];
    }

    $lines = array_filter(explode("\n", $output), static fn(string $l): bool => !str_starts_with($l, '=='));

    return ['error' => substr(trim(implode("\n", $lines)) ?: "exit {$code}: " . substr($output, -300), 0, 500)];
}

/**
 * Runs the commands with up to $jobs at a time. Counts do not depend on load, so parallel runs measure the same.
 *
 * @param array<string, string> $commands key => shell command
 * @return array<string, array{ir: int}|array{error: string}>
 */
function pool(array $commands, int $jobs): array
{
    $results = [];
    $running = [];
    $queue = $commands;
    $done = 0;
    $total = count($commands);
    while ($queue !== [] || $running !== []) {
        while ($queue !== [] && count($running) < $jobs) {
            $key = array_key_first($queue);
            $process = proc_open(['sh', '-c', $queue[$key]], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            unset($queue[$key]);
            stream_set_blocking($pipes[1], false);
            $running[$key] = [$process, $pipes, ''];
        }

        foreach ($running as $key => [$process, $pipes]) {
            $running[$key][2] .= (string) stream_get_contents($pipes[1]);
            if (proc_get_status($process)['running']) {
                continue;
            }

            $running[$key][2] .= (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $results[$key] = parse($running[$key][2], proc_close($process));
            unset($running[$key]);
            fprintf(STDERR, "\r%d / %d runs", ++$done, $total);
        }

        usleep(20_000);
    }

    fwrite(STDERR, "\n");

    return $results;
}

$cases = [];
foreach (Plan::FRAMEWORKS as $fw) {
    foreach (Plan::inprocScenarios() as $scenario) {
        if ($only !== null && !in_array($fw, $only, true) && !in_array($scenario, $only, true)) {
            continue;
        }

        foreach ([false, true] as $tuned) {
            $cases[] = compact('fw', 'scenario', 'tuned');
        }
    }
}

// Every distinct run, each $repeat times: n = 0 once per case, n requests once per case and mode.
$commands = [];
foreach ($cases as $c) {
    foreach ([['boot', 0], ['worker', $n], ['classic', $n]] as [$mode, $count]) {
        for ($r = 0; $r < $repeat; $r++) {
            $commands["{$c['fw']}|{$c['scenario']}|" . (int) $c['tuned'] . "|{$mode}|{$r}"]
                = command($compare, $c['tuned'], $c['fw'], $c['scenario'], $mode === 'boot' ? 'worker' : $mode, $count);
        }
    }
}

$started = hrtime(true);
$runs = pool($commands, $jobs);
$seconds = (int) round((hrtime(true) - $started) / 1e9);

$rows = [];
$spreads = [];
foreach ($cases as $c) {
    $key = "{$c['fw']}|{$c['scenario']}|" . (int) $c['tuned'];
    $irs = static fn(string $mode): array => array_map(static fn(int $r): array => $runs["{$key}|{$mode}|{$r}"], range(0, $repeat - 1));
    $zero = $irs('boot');
    foreach (['worker', 'classic'] as $mode) {
        $row = ['fw' => $c['fw'], 'scenario' => $c['scenario'], 'mode' => $mode, 'tuned' => $c['tuned']];
        $bad = array_values(array_filter([...$zero, ...$irs($mode)], static fn(array $r): bool => isset($r['error'])));
        if ($bad !== []) {
            $rows[] = $row + ['ir' => null, 'error' => $bad[0]['error']];
            continue;
        }

        // Repeat r of the n run against repeat r of the n = 0 run; the median over the repeats, and how far they lie apart.
        $per = [];
        foreach ($irs($mode) as $r => $counted) {
            $per[] = ($counted['ir'] - $zero[$r]['ir']) / $n;
        }

        sort($per);
        $median = $per[intdiv(count($per), 2)];
        $spread = $median > 0 ? (end($per) - $per[0]) / $median * 100 : 0.0;
        $spreads[] = $spread;
        $rows[] = $row + ['ir' => (int) round($median), 'spreadPct' => round($spread, 4)];
    }
}

$report = [
    'method' => "valgrind --tool=cachegrind --cache-sim=no (guest instructions, Ir), PHP with opcache.enable_cli=1 and the JIT off, in Linux ("
        . trim((string) shell_exec('docker run --rm --entrypoint uname ' . IMAGE . ' -m'))
        . "). (Ir_{$n} - Ir_0) / {$n}: worker is one request on a booted app, classic is the app built plus one request.",
    'image' => IMAGE . ' (dunglas/frankenphp:1-php8.5 + valgrind ' . trim((string) shell_exec('docker run --rm --entrypoint valgrind ' . IMAGE . ' --version')) . ')',
    'php' => trim((string) shell_exec('docker run --rm --entrypoint php ' . IMAGE . ' -r "echo PHP_VERSION;"')),
    'n' => $n,
    'repeat' => $repeat,
    'runs' => count($commands),
    'seconds' => $seconds,
    'maxSpreadPct' => $spreads === [] ? 0.0 : round(max($spreads), 4),
    'at' => gmdate('c'),
    'rows' => $rows,
];

@mkdir(dirname($out), recursive: true);
file_put_contents($out . '.tmp', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
rename($out . '.tmp', $out);

$failed = count(array_filter($rows, static fn(array $r): bool => isset($r['error'])));
printf("%d rows, %d failed, %d runs in %d s, largest spread between repeats %.4f%%\n", count($rows), $failed, count($commands), $seconds, $report['maxSpreadPct']);
$failed === 0 || exit(1);

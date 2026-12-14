<?php

/**
 * Measures one sample of the plan and prints it as one JSON object. A failure is a result too: it is printed with
 * what was seen (status counts, client errors, the message) and exit code 0, so continuous.sh records it and moves
 * on. Exit code 75 means "not now" (Docker is not answering): nothing is recorded and the sample is tried again later.
 *
 *   php bench/compare/measure.php <sample id>        (ids: php bench/compare/plan.php list)
 */

declare(strict_types=1);

use Bench\Plan;

require __DIR__ . '/vendor/autoload.php';

const IMAGE = 'dunglas/frankenphp:1-php8.5';
const OHA = 'ghcr.io/hatoo/oha:1.17.0';
// A second run beside a measurement (a smoke test) sets its own: BENCH_CONTAINER and BENCH_PORT.
define('CONTAINER', getenv('BENCH_CONTAINER') ?: 'bench-compare');
define('PROBE_PORT', (int) (getenv('BENCH_PORT') ?: 29_600));
const TEMPFAIL = 75;

$id = $argv[1] ?? '';
$sample = array_find(Plan::samples(), static fn(array $s): bool => $s['id'] === $id);
if ($sample === null) {
    fwrite(STDERR, "unknown sample: {$id}\n");
    exit(2);
}

$result = $sample['kind'] === 'inproc' ? inproc($sample) : http($sample);
echo json_encode($sample + $result + ['at' => gmdate('c')], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";

/**
 * One in-process sample with PHPBench (benchmarks/InprocBench.php): ten iterations of 2,000 requests, each iteration
 * in a fresh process. Classic samples time the boot alone too. Time is the median of the iterations' averages;
 * memory is the iterations' peak above PHPBench's own (benchNothing, measured once).
 *
 * @return array<string, mixed>
 */
function inproc(array $sample): array
{
    $subjects = $sample['mode'] === 'worker' ? 'benchWorker' : 'bench(Classic|Boot|Once)';
    $runs = phpbench("InprocBench::{$subjects}\$", '^' . preg_quote("{$sample['fw']} {$sample['case']}") . '$');
    if (isset($runs['error'])) {
        return $runs;
    }

    $main = $runs[$sample['mode'] === 'worker' ? 'benchWorker' : 'benchClassic'] ?? null;
    if ($main === null) {
        return ['error' => 'PHPBench measured nothing'];
    }

    $base = baseline();
    $files = json_decode((string) strrchr("\n" . trim((string) shell_exec(sprintf(
        '%s %s %s %s 2>/dev/null',
        escapeshellarg(PHP_BINARY),
        escapeshellarg(__DIR__ . '/files.php'),
        $sample['fw'],
        escapeshellarg($sample['case']),
    ))), "\n"), true);

    return [
        'us' => $main['us'],
        'rstdev' => $main['rstdev'],
        // Worker: one app serving every request, leaks included. Classic: one build and one request, as php-fpm runs
        // it; a loop of builds would count the garbage a process never lives long enough to collect.
        'peakKb' => (int) round(
            (($sample['mode'] === 'worker' ? $main : $runs['benchOnce'] ?? $main)['memPeak'] - $base['memPeak']) / 1_024,
        ),
        'bootUs' => $runs['benchBoot']['us'] ?? null,
        'files' => is_array($files) ? $files['files'] : null,
    ];
}

/**
 * Runs PHPBench and reads its XML dump: subject => median µs, relative deviation %, peak bytes.
 *
 * @return array<string, array{us: float, rstdev: float, memPeak: int}>|array{error: string}
 */
function phpbench(string $filter, ?string $variant): array
{
    $dump = tempnam(sys_get_temp_dir(), 'bench-compare-');
    $output = (string) shell_exec(sprintf(
        'cd %s && %s %s run --filter=%s %s --dump-file=%s --report=aggregate 2>&1',
        escapeshellarg(__DIR__),
        escapeshellarg(PHP_BINARY),
        escapeshellarg(__DIR__ . '/tools/phpbench/vendor/bin/phpbench'),
        escapeshellarg($filter),
        $variant === null ? '' : '--variant=' . escapeshellarg($variant),
        escapeshellarg($dump),
    ));
    $xml = @simplexml_load_file($dump);
    @unlink($dump);
    if ($xml === false) {
        return ['error' => substr(trim($output), -500) ?: 'PHPBench wrote no dump'];
    }

    $runs = [];
    foreach ($xml->xpath('//subject') as $subject) {
        foreach ($subject->variant as $variantNode) {
            if (isset($variantNode->errors->error)) {
                return ['error' => substr((string) $variantNode->errors->error, 0, 500)];
            }

            $times = [];
            $peak = 0;
            foreach ($variantNode->iteration as $iteration) {
                $times[] = (float) $iteration['time-avg'];
                $peak = max($peak, (int) $iteration['mem-peak']);
            }

            if ($times === []) {
                continue;
            }

            sort($times);
            $mean = array_sum($times) / count($times);
            $sd = sqrt(array_sum(array_map(static fn(float $t): float => ($t - $mean) ** 2, $times)) / count($times));
            $runs[(string) $subject['name']] = [
                'us' => round($times[intdiv(count($times), 2)], 2),
                'rstdev' => round($sd / $mean * 100, 1),
                'memPeak' => $peak,
            ];
        }
    }

    return $runs;
}

/** @return array{us: float, rstdev: float, memPeak: int} PHPBench's own cost, measured once per results directory */
function baseline(): array
{
    $file = __DIR__ . '/results/baseline.json';
    if (is_file($file)) {
        return json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    }

    $runs = phpbench('InprocBench::benchNothing$', null);
    $base = $runs['benchNothing'] ?? throw new RuntimeException('PHPBench baseline failed: ' . json_encode($runs));
    @mkdir(dirname($file), recursive: true);
    file_put_contents($file, json_encode($base, JSON_THROW_ON_ERROR));

    return $base;
}

/** @return array<string, mixed> */
function http(array $sample): array
{
    docker('info --format {{.ServerVersion}}', $ok);
    if (!$ok) {
        fwrite(STDERR, "docker is not answering\n");
        exit(TEMPFAIL);
    }

    $case = Plan::httpCases()[$sample['case']];
    docker('rm -f ' . CONTAINER);
    $started = docker(sprintf(
        'run -d --rm --name %s %s -p 127.0.0.1:%d:8080 -e BENCH_MODE=%s -e BENCH_TUNED=%d -e BENCH_FW=%s -e BENCH_SCENARIO=%s -v %s:/app:ro -v %s:/usr/local/etc/php/conf.d/zz-bench.ini:ro %s frankenphp run --config /app/frankenphp/Caddyfile',
        CONTAINER,
        ($case['pinned'] ?? false) ? '--cpuset-cpus=0-3' : '--cpus=4',
        PROBE_PORT,
        Plan::shape($sample['mode']),
        (int) Plan::isTuned($sample['mode']),
        $sample['fw'],
        escapeshellarg($case['scenario']),
        escapeshellarg(__DIR__),
        escapeshellarg(__DIR__ . '/frankenphp/' . (Plan::isTuned($sample['mode']) ? 'opcache-tuned.ini' : 'opcache.ini')),
        IMAGE,
    ), $ok);
    if (!$ok) {
        return ['error' => 'the server did not start: ' . substr($started, 0, 300)];
    }

    try {
        // Ready means the app answers the case correctly, not merely that the port is open.
        $probe = ['error' => 'not probed'];
        for ($try = 0; $try < 60; $try++) {
            $probe = probe($case);
            if (!isset($probe['error'])) {
                break;
            }

            usleep(250_000);
        }

        if (isset($probe['error'])) {
            return ['error' => $probe['error'], 'serverLog' => substr(docker('logs --tail 20 ' . CONTAINER), -1_000)];
        }

        oha($case, min(2_000, $case['n']), min($case['c'], 16)); // warm opcache and every worker or thread
        $run = oha($case, $case['n'], $case['c']);

        return $run + ['server' => $probe['server']];
    } finally {
        docker('rm -f ' . CONTAINER);
    }
}

/** Runs a docker command, returns its output; $ok tells whether it exited 0. */
function docker(string $args, ?bool &$ok = null): string
{
    exec('docker ' . $args . ' 2>&1', $lines, $code);
    $ok = $code === 0;

    return implode("\n", $lines);
}

/** @return array{server: string}|array{error: string} */
function probe(array $case): array
{
    $context = stream_context_create(['http' => [
        'method' => $case['method'],
        'ignore_errors' => true,
        'timeout' => 5,
        'header' => "Accept: application/json\r\n" . ($case['body'] === null ? '' : "Content-Type: application/json\r\n"),
        'content' => $case['body'] ?? '',
    ]]);
    $http_response_header = [];
    $body = @file_get_contents('http://127.0.0.1:' . PROBE_PORT . $case['uri'], false, $context);
    if ($body === false) {
        return ['error' => 'no answer'];
    }

    $status = preg_match('#^HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $m) === 1 ? (int) $m[1] : 0;
    if ($status !== $case['status']) {
        return ['error' => "answered {$status}, expected {$case['status']}: " . substr($body, 0, 200)];
    }

    if ($case['json'] !== null && json_decode($body, true) !== $case['json']) {
        return ['error' => 'wrong body: ' . substr($body, 0, 200)];
    }

    $powered = preg_grep('/^X-Powered-By:/i', $http_response_header);

    return ['server' => trim(substr((string) reset($powered), 13))];
}

/**
 * oha runs in a container on the server's own network namespace: loopback inside the Docker VM, no port mapping,
 * the same path for every framework.
 *
 * @return array<string, mixed>
 */
function oha(array $case, int $requests, int $connections): array
{
    $args = ['-n', (string) $requests, '-c', (string) $connections, '--no-tui', '--output-format', 'json', '-m', $case['method'], '-H', 'Accept: application/json'];
    if ($case['body'] !== null) {
        array_push($args, '-T', 'application/json', '-d', $case['body']);
    }

    $args[] = 'http://127.0.0.1:8080' . $case['uri'];
    $pin = ($case['pinned'] ?? false) ? '--cpuset-cpus=4-5 ' : '';
    $json = docker('run --rm ' . $pin . '--network container:' . CONTAINER . ' ' . OHA . ' ' . implode(' ', array_map('escapeshellarg', $args)), $ok);
    $data = json_decode(substr($json, (int) strpos($json, '{')), true);
    if (!is_array($data) || !isset($data['summary'])) {
        return ['error' => 'oha: ' . substr($json, 0, 300)];
    }

    $codes = array_map('intval', $data['statusCodeDistribution'] ?? []);
    $errors = array_map('intval', $data['errorDistribution'] ?? []);
    $good = $codes[(string) $case['status']] ?? 0;
    $row = [
        'n' => $requests,
        'c' => $connections,
        'rps' => round((float) $data['summary']['requestsPerSec'], 1),
        'p50ms' => round((float) ($data['latencyPercentiles']['p50'] ?? 0) * 1_000, 3),
        'p99ms' => round((float) ($data['latencyPercentiles']['p99'] ?? 0) * 1_000, 3),
        'ok' => $good,
        'statuses' => $codes,
    ];
    if ($good !== $requests) {
        $row['errors'] = $errors;
        $row['error'] = $errors !== []
            ? array_key_first($errors) . ' (' . array_sum($errors) . ' of ' . $requests . ')'
            : "{$good} of {$requests} answered {$case['status']}";
    }

    return $row;
}

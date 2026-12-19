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

const IMAGE = 'dunglas/frankenphp:1-php8.5@sha256:94e4b93b374810913d093166f516a04622bb93129808e6fa7ebbe1f20a2e6a7b';
const OHA = 'ghcr.io/hatoo/oha:1.17.0@sha256:9e8cd7468794d692acda410de42738aa1d2fa0268a5c56d1d58581874ee2b0eb';
// A second run beside a measurement (a smoke test) sets its own: BENCH_CONTAINER and BENCH_PORT.
define('CONTAINER', getenv('BENCH_CONTAINER') ?: 'bench-compare');
define('PROBE_PORT', (int) (getenv('BENCH_PORT') ?: 29_600));
const TEMPFAIL = 75;
const WORKERS = 4; // worker.caddy: `num 4`
const WARMUP_SECONDS = 12;

$id = $argv[1] ?? '';
if ($id === 'warmup') {
    echo json_encode(warmup(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
    exit(0);
}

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
    $probe = start($case, $sample['mode'], $sample['fw']);
    try {
        if (isset($probe['error'])) {
            return $probe;
        }

        oha($case, min(2_000, $case['n']), min($case['c'], 16)); // warm opcache and every worker or thread
        // Worker mode: the server-side time per request during the run itself (src/Stats.php, queueing included), not the warm-up.
        $worker = Plan::shape($sample['mode']) === 'worker';
        $before = $worker ? threadStats() : null;
        $run = oha($case, $case['n'], $case['c']);
        $after = $worker ? threadStats() : null;

        return $run + ['server' => $probe['server']] + ($worker ? serverTime($before, $after) : []);
    } finally {
        docker('rm -f ' . CONTAINER);
    }
}

/**
 * The discarded warm-up (continuous.sh runs it before the first HTTP sample of a run and of every pass, and after
 * a wait for Docker or Low Power Mode): the raw hello app in worker mode, driven for WARMUP_SECONDS by the same oha
 * image on the same path as a sample, so the Docker VM, the CPU and the image are as awake as they will be. Nothing
 * of it is recorded: the output is a log line.
 *
 * @return array<string, mixed>
 */
function warmup(): array
{
    docker('info --format {{.ServerVersion}}', $ok);
    if (!$ok) {
        fwrite(STDERR, "docker is not answering\n");
        exit(TEMPFAIL);
    }

    $case = Plan::httpCases()['hello'];
    $started = microtime(true);
    $probe = start($case, 'worker', 'raw');
    try {
        $run = isset($probe['error']) ? $probe : oha($case, 0, 16, WARMUP_SECONDS);
    } finally {
        docker('rm -f ' . CONTAINER);
    }

    return ['warmup' => isset($run['error']) ? $run['error'] : "{$run['n']} requests, {$run['rps']} req/s"]
        + ['seconds' => round(microtime(true) - $started, 1)];
}

/**
 * Starts the server of a sample and waits until the app answers the case correctly (not merely until the port is
 * open). Returns the probe: ['server' => ...], or ['error' => ..., 'serverLog' => ...].
 *
 * @return array<string, mixed>
 */
function start(array $case, string $runtime, string $fw): array
{
    docker('rm -f ' . CONTAINER);
    $started = docker(sprintf(
        'run -d --rm --name %s %s -p 127.0.0.1:%d:8080 -e BENCH_MODE=%s -e BENCH_TUNED=%d -e BENCH_FW=%s -e BENCH_SCENARIO=%s -v %s:/app:ro -v %s:/usr/local/etc/php/conf.d/zz-bench.ini:ro %s frankenphp run --config /app/frankenphp/Caddyfile',
        CONTAINER,
        ($case['pinned'] ?? false) ? '--cpuset-cpus=0-3' : '--cpus=4',
        PROBE_PORT,
        Plan::shape($runtime),
        (int) Plan::isTuned($runtime),
        Plan::appOf($fw),
        escapeshellarg($case['scenario']),
        escapeshellarg(__DIR__),
        escapeshellarg(__DIR__ . '/frankenphp/' . (Plan::isTuned($runtime) ? 'opcache-tuned.ini' : 'opcache.ini')),
        IMAGE,
    ), $ok);
    if (!$ok) {
        return ['error' => 'the server did not start: ' . substr($started, 0, 300)];
    }

    $probe = ['error' => 'not probed'];
    for ($try = 0; $try < 60; $try++) {
        $probe = probe($case);
        if (!isset($probe['error'])) {
            return $probe;
        }

        usleep(250_000);
    }

    return ['error' => $probe['error'], 'serverLog' => substr(docker('logs --tail 20 ' . CONTAINER), -1_000)];
}

/**
 * Every worker thread's counters (src/Stats.php), thread id => snapshot. A burst of stats requests, eight at a time on
 * their own connections, until all four threads have answered; null when some never did within 200 requests.
 *
 * @return array<string, array{n: int, sum: float, perUs: int, hist: array<int, int>}>|null
 */
function threadStats(): ?array
{
    $seen = [];
    for ($sent = 0; $sent < 200 && count($seen) < WORKERS; $sent += 8) {
        $multi = curl_multi_init();
        $handles = [];
        for ($i = 0; $i < 8; $i++) {
            $handles[] = $handle = curl_init('http://127.0.0.1:' . PROBE_PORT . '/__bench_stats');
            curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_FRESH_CONNECT => true]);
            curl_multi_add_handle($multi, $handle);
        }

        do {
            curl_multi_exec($multi, $active);
            $active && curl_multi_select($multi, 1.0);
        } while ($active);

        foreach ($handles as $handle) {
            $snapshot = json_decode((string) curl_multi_getcontent($handle), true);
            if (is_array($snapshot) && isset($snapshot['id'])) {
                $snapshot['hist'] = (array) $snapshot['hist'];
                $seen[$snapshot['id']] = $snapshot;
            }

            curl_multi_remove_handle($multi, $handle);
        }

        curl_multi_close($multi);
    }

    return count($seen) === WORKERS ? $seen : null;
}

/**
 * What the workers did between two snapshots: the median and the mean of the µs per request, and how many requests.
 * The median is the headline (one slow request, a GC run, does not move it); it is read off the histogram, so it is
 * as fine as a bucket (a quarter of a microsecond). Null values when a snapshot is missing.
 *
 * @return array{server_us: ?float, server_us_mean?: float, server_n?: int}
 */
function serverTime(?array $before, ?array $after): array
{
    if ($before === null || $after === null) {
        return ['server_us' => null];
    }

    $n = 0;
    $sum = 0.0;
    $hist = [];
    foreach ($after as $id => $now) {
        $then = $before[$id] ?? ['n' => 0, 'sum' => 0.0, 'hist' => []];
        $n += $now['n'] - $then['n'];
        $sum += $now['sum'] - $then['sum'];
        foreach ($now['hist'] as $bucket => $count) {
            $delta = $count - ($then['hist'][$bucket] ?? 0);
            $delta > 0 && $hist[(int) $bucket] = ($hist[(int) $bucket] ?? 0) + $delta;
        }
    }

    if ($n <= 0) {
        return ['server_us' => null];
    }

    ksort($hist);
    $seen = 0;
    $median = 0.0;
    foreach ($hist as $bucket => $count) {
        $seen += $count;
        if ($seen * 2 >= $n) {
            $median = ($bucket + 0.5) / 4; // Stats::PER_US
            break;
        }
    }

    return ['server_us' => round($median, 2), 'server_us_mean' => round($sum / $n, 2), 'server_n' => $n];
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
function oha(array $case, int $requests, int $connections, int $seconds = 0): array
{
    // $seconds > 0 runs for that long instead of for a request count (the warm-up).
    $args = [...($seconds > 0 ? ['-z', "{$seconds}s"] : ['-n', (string) $requests]), '-c', (string) $connections, '--no-tui', '--output-format', 'json', '-m', $case['method'], '-H', 'Accept: application/json'];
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
    $seconds > 0 && $requests = array_sum($codes);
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

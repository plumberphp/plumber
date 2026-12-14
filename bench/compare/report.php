<?php

/**
 * Folds every result file into the JSON the docs page renders (docs/.vitepress/bench-reference/compare.json):
 * per framework and case, the median of the good samples, the spread between them, and any failure as a result.
 * continuous.sh runs it after every sample, so the page follows the run while it goes.
 *
 *   php bench/compare/report.php
 */

declare(strict_types=1);

use Bench\Plan;
use Bench\Tuning;

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/../support.php';

$out = $argv[1] ?? dirname(__DIR__, 2) . '/docs/.vitepress/bench-reference/compare.json';

$samples = Plan::samples();
$results = [];
foreach ($samples as $sample) {
    $file = Plan::resultFile($sample['id']);
    if (is_file($file)) {
        $results[] = json_decode((string) file_get_contents($file), true) + $sample;
    }
}

function median(array $values): float
{
    sort($values);
    $n = count($values);

    return $n % 2 === 1 ? (float) $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2;
}

function spread(array $values): float
{
    $mid = median($values);

    return $mid > 0 ? round((max($values) - min($values)) / $mid * 100, 1) : 0.0;
}

/** @return array<string, list<array<string, mixed>>> */
function byKey(array $results, string $kind): array
{
    $grouped = [];
    foreach ($results as $r) {
        if ($r['kind'] === $kind) {
            $grouped["{$r['mode']}|{$r['case']}|{$r['fw']}"][] = $r;
        }
    }

    return $grouped;
}

/** Failures are results: how many runs failed and what the client saw. */
function failure(array $runs): array
{
    $bad = array_values(array_filter($runs, static fn(array $r): bool => isset($r['error'])));
    if ($bad === []) {
        return [];
    }

    $sent = array_sum(array_map(static fn(array $r): int => (int) ($r['n'] ?? 0), $runs));
    $ok = array_sum(array_map(static fn(array $r): int => (int) ($r['ok'] ?? 0), $runs));

    return [
        'failedRuns' => count($bad),
        'error' => $bad[0]['error'],
        'successPct' => $sent > 0 ? round($ok / $sent * 100, 1) : 0.0,
    ];
}

$inproc = [];
foreach (byKey($results, 'inproc') as $runs) {
    $good = array_values(array_filter($runs, static fn(array $r): bool => !isset($r['error'])));
    $first = $runs[0];
    $us = $good === [] ? null : round(median(array_column($good, 'us')), 2);
    $inproc[] = [
        'fw' => $first['fw'],
        'scenario' => $first['case'],
        'mode' => $first['mode'],
        'us' => $us,
        'rps' => $us === null ? null : (int) round(1e6 / $us),
        'rstdev' => $good === [] ? null : median(array_column($good, 'rstdev')),
        'bootUs' => $good === [] ? null : round(median(array_column($good, 'bootUs')), 2),
        'peakKb' => $good[0]['peakKb'] ?? null,
        'files' => $good[0]['files'] ?? null,
        'spreadPct' => $good === [] ? null : spread(array_column($good, 'us')),
        'samples' => count($runs),
    ] + failure($runs);
}

$http = [];
$byCase = byKey($results, 'http');
foreach ([...Plan::RUNTIMES, ...Plan::TUNED_RUNTIMES] as $runtime) {
    foreach (Plan::groups() as $group => $labels) {
        foreach ($labels as $label => $key) {
            foreach (Plan::frameworksFor(Plan::httpCases()[$key], Plan::isTuned($runtime)) as $fw) {
                $runs = $byCase["{$runtime}|{$key}|{$fw}"] ?? [];
                if ($runs === []) {
                    continue;
                }

                $good = array_values(array_filter($runs, static fn(array $r): bool => !isset($r['error'])));
                $case = Plan::httpCases()[$key];
                $http[] = [
                    'fw' => $fw,
                    'runtime' => $runtime,
                    'group' => $group,
                    'label' => $label,
                    'case' => $key,
                    'c' => $case['c'],
                    'n' => $case['n'],
                    'rps' => $good === [] ? null : (int) round(median(array_column($good, 'rps'))),
                    'p50ms' => $good === [] ? null : round(median(array_column($good, 'p50ms')), 3),
                    'p99ms' => $good === [] ? null : round(median(array_column($good, 'p99ms')), 3),
                    'spreadPct' => $good === [] ? null : spread(array_column($good, 'rps')),
                    // Worker only: µs per request inside the worker (src/Stats.php), median over the passes.
                    'serverUs' => ($us = array_column(array_filter($good, static fn(array $r): bool => isset($r['server_us'])), 'server_us')) === [] ? null : round(median($us), 2),
                    'samples' => count($runs),
                ] + failure($runs);
            }
        }
    }
}

/**
 * The noise floor, from the A/A samples (Plan::AA): Plumber measured twice per pass and case, so |A - A'| / mean is
 * what measuring alone moves a number by. Per case: the median over the passes. For a case with no A/A pair: the
 * 75th percentile (nearest rank) of the same runtime's per-case floors, so one noisy case does not make everything
 * a tie and a typical one is not ignored.
 *
 * @return array{cases: array<string, float>, global: array<string, float>}
 */
function noise(array $byCase): array
{
    $cases = [];
    foreach (Plan::RUNTIMES as $runtime) {
        foreach (Plan::AA_CASES as $key) {
            $pairs = [];
            foreach ($byCase["{$runtime}|{$key}|plumber"] ?? [] as $a) {
                $b = array_find($byCase["{$runtime}|{$key}|" . Plan::AA] ?? [], static fn(array $r): bool => $r['pass'] === $a['pass']);
                if ($b !== null && !isset($a['error']) && !isset($b['error']) && ($a['rps'] + $b['rps']) > 0) {
                    $pairs[] = abs($a['rps'] - $b['rps']) / (($a['rps'] + $b['rps']) / 2) * 100;
                }
            }

            if ($pairs !== []) {
                $cases["{$runtime}|{$key}"] = round(median($pairs), 2);
            }
        }
    }

    $global = [];
    foreach (Plan::RUNTIMES as $runtime) {
        $floors = array_values(array_filter($cases, static fn(string $k): bool => str_starts_with($k, "{$runtime}|"), ARRAY_FILTER_USE_KEY));
        sort($floors);
        $global[$runtime] = $floors === [] ? 0.0 : $floors[(int) ceil(0.75 * count($floors)) - 1];
    }

    return ['cases' => $cases, 'global' => $global];
}

$installed = json_decode((string) file_get_contents(__DIR__ . '/vendor/composer/installed.json'), true);
$version = static fn(string $name): string => array_find(
    $installed['packages'],
    static fn(array $p): bool => $p['name'] === $name,
)['version'] ?? '?';
$server = array_find($results, static fn(array $r): bool => isset($r['server']))['server'] ?? null;
$failed = count(array_filter($results, static fn(array $r): bool => isset($r['error'])));
$last = $results === [] ? null : max(array_column($results, 'at'));

$report = [
    'environment' => bench_environment() + [
        'versions' => [
            'plumber' => 'plumberphp/core @ ' . trim((string) shell_exec('git -C ' . escapeshellarg(__DIR__) . ' rev-parse --short HEAD'))
                . (shell_exec('git -C ' . escapeshellarg(__DIR__) . ' status --porcelain -- ../../packages/core/src') ? ' with uncommitted changes' : ''),
            'slim' => "slim/slim {$version('slim/slim')}, slim/psr7 {$version('slim/psr7')} (tuned: nyholm/psr7 {$version('nyholm/psr7')}), php-di/php-di {$version('php-di/php-di')}",
            'flight' => "flightphp/core {$version('flightphp/core')}, php-di/php-di {$version('php-di/php-di')}",
        ],
        'inproc' => 'PHPBench 1.4 (tools/phpbench): 10 iterations of 2,000 requests, each iteration in a fresh process',
        'passes' => Plan::PASSES,
        // The "best setup" (runtimes worker-tuned and classic-tuned, every HTTP case): the same server shape,
        // the knobs of every framework in src/Tuning.php.
        // The A/A noise floor, in percent of requests per second: the page calls a gap inside it a tie.
        'noise' => noise($byCase) + ['method' => 'Plumber measured twice per case and pass (|A-A\'|/mean of requests per second); per case the median over the passes, for the other cases the 75th percentile of the runtime\'s per-case floors.'],
        'tuning' => [
            'knobs' => Tuning::all(),
            'notes' => Tuning::notes(),
            'considered' => Tuning::considered(),
            'cases' => array_keys(Plan::httpCases()),
        ],
        'http' => [
            'server' => 'FrankenPHP (dunglas/frankenphp:1-php8.5) in Docker, 4 CPUs, 4 threads/workers',
            'php' => $server,
            'client' => 'oha 1.17.0 in the server container\'s network namespace, keep-alive',
        ],
    ],
    'progress' => [
        'done' => count($results),
        'total' => count($samples),
        'failed' => $failed,
        'pass' => $results === [] ? 0 : max(array_column($results, 'pass')),
        'complete' => count($results) === count($samples),
        'updatedAt' => $last,
    ],
    'inproc' => $inproc,
    'http' => $http,
    // security.php: written once per run, not per sample.
    'security' => is_file(__DIR__ . '/results/security.json')
        ? json_decode((string) file_get_contents(__DIR__ . '/results/security.json'), true, flags: JSON_THROW_ON_ERROR)
        : null,
    // instructions/run.php: written once per run, not per sample.
    'instructions' => is_file(__DIR__ . '/results/instructions.json')
        ? json_decode((string) file_get_contents(__DIR__ . '/results/instructions.json'), true, flags: JSON_THROW_ON_ERROR)
        : null,
];

@mkdir(dirname($out), recursive: true);
$tmp = $out . '.tmp';
file_put_contents($tmp, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
rename($tmp, $out); // atomic: the dev server never reads half a file

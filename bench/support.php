<?php

/**
 * Shared by the bench scripts: timing and the --json output the docs site renders its numbers from.
 */

declare(strict_types=1);

/**
 * Median nanoseconds per call over $rounds rounds: one noisy round (a background task, a clock change) moves
 * the mean, not the median.
 *
 * @param Closure(): void $call
 */
function bench_ns(Closure $call, int $iterations, int $rounds = 5, int $warmup = 500): float
{
    for ($i = 0; $i < $warmup; $i++) {
        $call();
    }

    $perRound = intdiv($iterations, $rounds);
    $samples = [];
    for ($round = 0; $round < $rounds; $round++) {
        $start = hrtime(true);
        for ($i = 0; $i < $perRound; $i++) {
            $call();
        }

        $samples[] = (hrtime(true) - $start) / $perRound;
    }

    sort($samples);

    return $samples[intdiv($rounds, 2)];
}

function bench_wants_json(): bool
{
    // getopt() reads the real arguments: dispatch.php rebuilds $_SERVER for every simulated request.
    return isset(getopt('', ['json'])['json']);
}

/**
 * @return array{php: string, cpu: string, os: string, commit: string, opcache: bool, jit: bool, measuredAt: string}
 */
function bench_environment(): array
{
    $cpuinfo = is_readable('/proc/cpuinfo') ? (string) file_get_contents('/proc/cpuinfo') : '';
    $m = [];
    $cpu = match (PHP_OS_FAMILY) {
        'Darwin' => trim((string) shell_exec('sysctl -n machdep.cpu.brand_string')),
        'Linux' => preg_match('/^model name\s*:\s*(.+)$/m', $cpuinfo, $m) === 1 ? trim($m[1]) : '',
        default => '',
    };
    $opcache = function_exists('opcache_get_status') && (opcache_get_status(false)['opcache_enabled'] ?? false);
    $jit = $opcache && (opcache_get_status(false)['jit']['on'] ?? false);

    $commit = trim((string) shell_exec('git rev-parse --short HEAD 2>/dev/null'));

    return [
        'php' => PHP_VERSION,
        'cpu' => $cpu !== '' ? $cpu : 'unknown CPU',
        'os' => PHP_OS_FAMILY,
        'commit' => $commit,
        'opcache' => $opcache,
        'jit' => $jit,
        'measuredAt' => gmdate('Y-m-d'),
    ];
}

/**
 * @param list<array<string, mixed>> $rows
 */
function bench_print_json(array $rows): void
{
    $json = json_encode(
        ['environment' => bench_environment(), 'rows' => $rows],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
    );
    echo $json, "\n";
}

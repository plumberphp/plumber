<?php

/**
 * Proves the tuned PHP setup is live under FrankenPHP: per framework and server shape (worker, classic), starts the
 * server the way measure.php does for a tuned sample (same image, ini, CPUs, preload), serves 2,000 `hello` requests,
 * then asks the same server for opcache's own account of itself: preload statistics, JIT and the ini that took effect.
 * The status script lives in a throwaway directory next to the app, so nothing in the measured path changes.
 *
 *   php bench/compare/tuned-check.php [plumber|slim|flight ...]
 */

declare(strict_types=1);

use Bench\Plan;

require __DIR__ . '/vendor/autoload.php';

const IMAGE = 'dunglas/frankenphp:1-php8.5@sha256:94e4b93b374810913d093166f516a04622bb93129808e6fa7ebbe1f20a2e6a7b';
const NAME = 'bench-check';
const PORT = 29_601;

$dir = sys_get_temp_dir() . '/bench-check-' . getmypid();
mkdir($dir);
file_put_contents("{$dir}/status.php", <<<'PHP'
    <?php
    $s = opcache_get_status(false);
    $ini = array_map('ini_get', array_combine($k = ['opcache.jit', 'opcache.jit_buffer_size', 'opcache.preload', 'opcache.save_comments', 'zend.assertions', 'opcache.memory_consumption', 'opcache.interned_strings_buffer', 'opcache.max_accelerated_files', 'opcache.enable_file_override', 'realpath_cache_size', 'realpath_cache_ttl'], $k));
    header('Content-Type: application/json');
    echo json_encode(['sapi' => PHP_SAPI, 'php' => PHP_VERSION, 'ini' => $ini, 'preload' => $s['preload_statistics'] ?? null, 'jit' => $s['jit'], 'cached' => $s['opcache_statistics']['num_cached_scripts'], 'hits' => $s['opcache_statistics']['hits'], 'memory' => $s['memory_usage']]);
    PHP);
file_put_contents("{$dir}/Caddyfile", <<<'CADDY'
    {
    	admin off
    	auto_https off
    	frankenphp {
    		num_threads 6
    	}
    }

    :8080 {
    	root * /app/frankenphp/public
    	log {
    		output discard
    	}
    	handle /__status {
    		rewrite * /status.php
    		php_server {
    			root /smoke
    		}
    	}
    	import /app/frankenphp/{$BENCH_MODE}.caddy
    }
    CADDY);

$cases = Plan::httpCases();
$all = in_array('--all', $argv, true);
// One probe per scenario: --all checks every scenario the plan measures, otherwise only `hello`.
$probes = ['hello' => $cases['hello']];
foreach ($all ? $cases : [] as $case) {
    $probes[$case['scenario']] ??= $case;
}

/** @return array{int, string}|null status and body, null when nothing answered */
$send = static function (array $case): ?array {
    $http_response_header = [];
    $context = stream_context_create(['http' => [
        'method' => $case['method'],
        'ignore_errors' => true,
        'timeout' => 5,
        'header' => "Accept: application/json\r\n" . ($case['body'] === null ? '' : "Content-Type: application/json\r\n"),
        'content' => $case['body'] ?? '',
    ]]);
    $body = @file_get_contents('http://127.0.0.1:' . PORT . $case['uri'], false, $context);

    return $body === false ? null : [preg_match('#^HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $m) === 1 ? (int) $m[1] : 0, $body];
};
$right = static fn(?array $answer, array $case): bool => $answer !== null && $answer[0] === $case['status'] && ($case['json'] === null || json_decode($answer[1], true) === $case['json']);

$status = 0;
$fws = array_values(array_filter(array_slice($argv, 1), static fn(string $a): bool => !str_starts_with($a, '-')));
foreach ($fws ?: Plan::FRAMEWORKS as $fw) {
    foreach (['worker', 'classic'] as $shape) {
        foreach ($probes as $scenario => $case) {
            passthru('docker rm -f ' . NAME . ' >/dev/null 2>&1');
            $cmd = sprintf(
                'docker run -d --rm --name %s --cpus=4 -p 127.0.0.1:%d:8080 -e BENCH_MODE=%s -e BENCH_TUNED=1 -e BENCH_FW=%s -e BENCH_SCENARIO=%s -v %s:/app:ro -v %s:/smoke:ro -v %s:/usr/local/etc/php/conf.d/zz-bench.ini:ro %s frankenphp run --config /smoke/Caddyfile 2>&1',
                NAME, PORT, $shape, $fw, $scenario, escapeshellarg(__DIR__), escapeshellarg($dir), escapeshellarg(__DIR__ . '/frankenphp/opcache-tuned.ini'), IMAGE,
            );
            exec($cmd, $out, $code);
            $answer = null;
            for ($i = 0; $i < 60 && $answer === null; $i++) {
                usleep(250_000);
                $answer = $send($case);
            }

            $ok = $right($answer, $case);
            for ($i = 0, $n = $scenario === 'hello' ? 2_000 : 50; $ok && $i < $n; $i++) {
                $ok = $right($send($case), $case);
            }

            echo "== {$fw} / {$shape} / {$scenario}: " . ($ok ? 'answers right' : 'WRONG ' . substr($answer[1] ?? 'no answer', 0, 200)) . "\n";
            $status |= $ok ? 0 : 1;
            if ($scenario !== 'hello') {
                continue;
            }

            $report = @file_get_contents('http://127.0.0.1:' . PORT . '/__status');
            if ($report === false) {
                echo shell_exec('docker logs --tail 15 ' . NAME . ' 2>&1'), "\n";
                $status = 1;
                continue;
            }

            $r = json_decode($report, true);
            $p = $r['preload'] ?? [];
            printf(
                "   %s PHP %s, preload: %d functions, %d classes, %d scripts, %.1f MB; JIT enabled=%s on=%s buffer %.1f of %.0f MB used; %d scripts cached, %d hits\n",
                $r['sapi'], $r['php'], count($p['functions'] ?? []), count($p['classes'] ?? []), count($p['scripts'] ?? []), ($p['memory_consumption'] ?? 0) / 1_048_576,
                var_export($r['jit']['enabled'], true), var_export($r['jit']['on'], true), ($r['jit']['buffer_size'] - $r['jit']['buffer_free']) / 1_048_576, $r['jit']['buffer_size'] / 1_048_576, $r['cached'], $r['hits'],
            );
            echo '   ini: ', json_encode($r['ini'], JSON_UNESCAPED_SLASHES), "\n";
            $runtime = $fw !== 'plumber' || in_array('plumber\\frankenphp\\frankenphpworkerruntime', array_map('strtolower', $p['classes'] ?? []), true);
            echo '   ', $fw === 'plumber' ? 'FrankenPhpWorkerRuntime ' . ($runtime ? 'is' : 'is NOT') . " among the preloaded classes\n" : '';
            $status |= $p !== [] && $r['jit']['on'] && $runtime ? 0 : 1;
        }
    }
}

passthru('docker rm -f ' . NAME . ' >/dev/null 2>&1');
exec('rm -rf ' . escapeshellarg($dir));
exit($status);

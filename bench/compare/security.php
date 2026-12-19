<?php

/**
 * Sends each framework the same hostile requests over HTTP (FrankenPHP worker mode, the apps' `security` scenario,
 * every framework as configured for the benchmark: production settings, no debug output) and records what came back.
 * A check passes when the answer is the safe one; the raw status and an excerpt are kept either way.
 *
 *   php bench/compare/security.php            # writes results/security.json
 */

declare(strict_types=1);

use Bench\Plan;

require __DIR__ . '/vendor/autoload.php';

const IMAGE = 'dunglas/frankenphp:1-php8.5@sha256:94e4b93b374810913d093166f516a04622bb93129808e6fa7ebbe1f20a2e6a7b';
const CONTAINER = 'bench-compare-security';
const PORT = 29_601;
const SECRETS = ['hunter2', 'db.internal', 'RuntimeException', '/app/', '#0 '];

/**
 * @return array<string, array{label: string, why: string, method: string, path: string, headers: list<string>, body: ?string, safe: Closure(int, string, array<string, string>): bool}>
 */
function checks(): array
{
    $json = ['Content-Type: application/json'];
    $deep = str_repeat('[', 10_000) . str_repeat(']', 10_000);
    $big = '{"blob":"' . str_repeat('x', 8 * 1_024 * 1_024) . '"}';
    $parsed = static fn(string $body): bool => isset(json_decode($body, true)['body']['name']);

    return [
        'error-leak' => [
            'label' => 'A failing handler',
            'why' => 'The exception message holds a host and a password: the client must not see it, nor a trace or a file path.',
            'method' => 'GET', 'path' => '/boom', 'headers' => [], 'body' => null,
            'safe' => static fn(int $status, string $body): bool => $status === 500
                && array_filter(SECRETS, static fn(string $s): bool => str_contains($body, $s)) === [],
        ],
        'malformed-json' => [
            'label' => 'Malformed JSON body',
            'why' => 'A client error, answered 400: not a 500, and not handled as if no body was sent.',
            'method' => 'POST', 'path' => '/echo', 'headers' => $json, 'body' => '{"name":',
            'safe' => static fn(int $status): bool => $status === 400,
        ],
        'deep-json' => [
            'label' => 'JSON nested 10,000 deep',
            'why' => 'Deep nesting costs memory and stack on decode and on every walk over the data: refused with a 4xx.',
            'method' => 'POST', 'path' => '/echo', 'headers' => $json, 'body' => $deep,
            'safe' => static fn(int $status): bool => $status >= 400 && $status < 500,
        ],
        'big-json' => [
            'label' => '8 MB JSON body',
            'why' => 'Decoding is bounded: a body far beyond what an API endpoint expects is refused (413) before it is decoded.',
            'method' => 'POST', 'path' => '/echo', 'headers' => $json, 'body' => $big,
            'safe' => static fn(int $status): bool => $status === 413,
        ],
        'infinite-number' => [
            'label' => 'JSON number 1e999',
            'why' => 'Decodes to INF, which no JSON response can carry: refused with a 400, not a 500 on the way out.',
            'method' => 'POST', 'path' => '/echo', 'headers' => $json, 'body' => '{"n":1e999}',
            'safe' => static fn(int $status): bool => $status === 400,
        ],
        'text-plain-json' => [
            'label' => 'JSON sent as text/plain',
            'why' => 'A browser sends text/plain across origins without a preflight: decoding it as JSON opens the API to CSRF.',
            'method' => 'POST', 'path' => '/echo', 'headers' => ['Content-Type: text/plain'], 'body' => '{"name":"ada"}',
            'safe' => static fn(int $status, string $body): bool => !($status === 200 && $parsed($body)),
        ],
        'method-override' => [
            'label' => 'POST with X-HTTP-Method-Override: DELETE',
            'why' => 'Honoured by default, a header turns a POST (or a form a browser can send) into a DELETE behind the back of method-based rules.',
            'method' => 'POST', 'path' => '/item', 'headers' => ['X-HTTP-Method-Override: DELETE'], 'body' => '',
            'safe' => static fn(int $status): bool => $status !== 200,
        ],
        'unknown-method' => [
            'label' => 'Unknown method (BREW)',
            'why' => 'Answered 405 or 501, not a 500 or a route that runs anyway.',
            'method' => 'BREW', 'path' => '/hello', 'headers' => [], 'body' => null,
            'safe' => static fn(int $status): bool => $status === 405 || $status === 501,
        ],
        'invalid-utf8' => [
            'label' => 'Invalid UTF-8 in a JSON body',
            'why' => 'A client error, answered 400, not a 500.',
            'method' => 'POST', 'path' => '/echo', 'headers' => $json, 'body' => "{\"name\":\"\xff\xfe\"}",
            'safe' => static fn(int $status): bool => $status === 400,
        ],
    ];
}

/** @return array{status: int, body: string, ms: float} */
function send(array $check): array
{
    $curl = curl_init('http://127.0.0.1:' . PORT . $check['path']);
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $check['method'],
        CURLOPT_HTTPHEADER => [...$check['headers'], 'Accept: application/json', 'Expect:'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
    ]);
    if ($check['body'] !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, $check['body']);
    }

    $start = hrtime(true);
    $body = curl_exec($curl);
    $ms = (hrtime(true) - $start) / 1e6;

    return [
        'status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
        'body' => is_string($body) ? $body : '',
        'ms' => round($ms, 1),
    ];
}

function docker(string $args, ?bool &$ok = null): string
{
    exec('docker ' . $args . ' 2>&1', $lines, $code);
    $ok = $code === 0;

    return implode("\n", $lines);
}

$results = [];
foreach (Plan::FRAMEWORKS as $fw) {
    docker('rm -f ' . CONTAINER);
    $started = docker(sprintf(
        'run -d --rm --name %s --cpus=4 -p 127.0.0.1:%d:8080 -e BENCH_MODE=worker -e BENCH_FW=%s -e BENCH_SCENARIO=security -v %s:/app:ro -v %s:/usr/local/etc/php/conf.d/zz-bench.ini:ro %s frankenphp run --config /app/frankenphp/Caddyfile',
        CONTAINER,
        PORT,
        $fw,
        escapeshellarg(__DIR__),
        escapeshellarg(__DIR__ . '/frankenphp/opcache.ini'),
        IMAGE,
    ), $ok);
    if (!$ok) {
        fwrite(STDERR, "{$fw}: the server did not start: {$started}\n");
        exit(1);
    }

    try {
        $ready = false;
        for ($try = 0; $try < 60 && !$ready; $try++) {
            $ready = send(['method' => 'GET', 'path' => '/hello', 'headers' => [], 'body' => null])['status'] === 200;
            $ready || usleep(250_000);
        }

        if (!$ready) {
            fwrite(STDERR, "{$fw}: never answered /hello\n" . docker('logs --tail 20 ' . CONTAINER) . "\n");
            exit(1);
        }

        foreach (checks() as $id => $check) {
            $answer = send($check);
            $safe = ($check['safe'])($answer['status'], $answer['body']);
            $results[] = [
                'fw' => $fw,
                'check' => $id,
                'safe' => $safe,
                'status' => $answer['status'],
                'ms' => $answer['ms'],
                'excerpt' => mb_substr(mb_scrub(trim(preg_replace('/\s+/', ' ', $answer['body']) ?? '')), 0, 160),
            ];
            fwrite(STDERR, sprintf("%-8s %-16s %s %d\n", $fw, $id, $safe ? 'safe  ' : 'UNSAFE', $answer['status']));
        }
    } finally {
        docker('rm -f ' . CONTAINER);
    }
}

$meta = array_map(
    static fn(array $c): array => ['label' => $c['label'], 'why' => $c['why']],
    checks(),
);
@mkdir(__DIR__ . '/results', recursive: true);
file_put_contents(
    __DIR__ . '/results/security.json',
    json_encode(['checks' => $meta, 'results' => $results, 'at' => gmdate('c')], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
);

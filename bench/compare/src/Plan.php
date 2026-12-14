<?php

declare(strict_types=1);

namespace Bench;

/**
 * Every measurement of the comparison, as a flat list of samples with stable ids. A sample is one framework, one
 * case, one runtime, one pass: continuous.sh measures the first one without a result file, so a crash, a reboot or a
 * Ctrl-C loses at most the sample in flight, and running it again resumes.
 *
 * Samples are ordered pass first: pass 1 covers every case once, so the docs page has a complete (if noisier) picture
 * early; passes 2 and 3 tighten the medians. Inside a pass the three frameworks take turns per case, so drift (heat,
 * background load) lands on all three alike.
 */
final class Plan
{
    public const array FRAMEWORKS = ['plumber', 'slim', 'flight'];

    public const int PASSES = 3;

    /**
     * The noise floor: Plumber measured twice, as two samples of their own, so the difference between the two is
     * what measuring alone does to a number. 'plumber-aa' builds exactly the Plumber app (see appOf()); it runs
     * after the three frameworks, in the default setups only, and never reaches the tables.
     */
    public const string AA = 'plumber-aa';

    /** The cases that have an A/A sample: the scenario group, one big response, one big request body. */
    public const array AA_CASES = ['empty', 'hello', 'param', 'routes20', 'routes200', 'miss20', 'controller', 'middleware', 'json', 'full', 'list-1000', 'post-16k'];


    /** HTTP runtimes: FrankenPHP with a fresh boot per request (php-fpm shape), or worker mode (boot once). */
    public const array RUNTIMES = ['worker', 'classic'];

    /**
     * The same two shapes with the "best setup" of every framework (see Tuning): runtime ids end in -tuned, and every
     * HTTP case runs in them, except that the no-framework floor (raw) has nothing to tune. The id of a tuned sample is
     * a new id, so the untuned samples and their results are untouched.
     */
    public const array TUNED_RUNTIMES = ['worker-tuned', 'classic-tuned'];

    /**
     * HTTP groups, in page order: group => label => case key. A case measured once can appear in several groups.
     *
     * @return array<string, array<string, string>>
     */
    public static function groups(): array
    {
        return [
            'scenario' => [
                'empty' => 'empty',
                'hello' => 'hello',
                'param' => 'param',
                'routes20' => 'routes20',
                'routes200' => 'routes200',
                'miss20' => 'miss20',
                'controller' => 'controller',
                'middleware' => 'middleware',
                'json' => 'json',
                'full' => 'full',
            ],
            'concurrency' => [
                'hello c=1' => 'pin-hello-c1',
                'hello c=4' => 'pin-hello-c4',
                'hello c=16' => 'pin-hello-c16',
                'hello c=64' => 'pin-hello-c64',
                'hello c=256' => 'pin-hello-c256',
                'full c=1' => 'pin-full-c1',
                'full c=16' => 'pin-full-c16',
                'full c=64' => 'pin-full-c64',
            ],
            'payload' => [
                'POST 64 B' => 'post-64',
                'POST 1 KB' => 'post-1k',
                'POST 16 KB' => 'post-16k',
                'POST 100 KB' => 'post-100k',
            ],
            'methods' => [
                'POST 1 KB' => 'post-1k',
                'PUT 1 KB' => 'put-1k',
                'PATCH 1 KB' => 'patch-1k',
                'DELETE 1 KB' => 'delete-1k',
            ],
            'response' => [
                'GET 10 items' => 'list-10',
                'GET 100 items' => 'list-100',
                'GET 1,000 items' => 'list-1000',
            ],
            'slow' => [
                '5 ms handler c=1' => 'slow-c1',
                '5 ms handler c=16' => 'slow',
                '5 ms handler c=64' => 'slow-c64',
            ],
        ];
    }

    /**
     * Every distinct HTTP case: the scenario the app is built for, what oha sends, and what must come back.
     *
     * @return array<string, array{scenario: string, method: string, uri: string, body: ?string, status: int, json: mixed, c: int, n: int, pinned?: bool, raw?: bool}>
     */
    public static function httpCases(): array
    {
        $all = Scenarios::all();
        $case = static function (string $scenario, array $over = []) use ($all): array {
            $spec = $all[$scenario];

            return $over + [
                'scenario' => $scenario,
                'method' => $spec['method'],
                'uri' => $spec['uri'],
                'body' => $spec['body'],
                'status' => $spec['status'],
                'json' => $spec['json'],
                'c' => 16,
                'n' => 20_000,
            ];
        };
        $echo = static function (string $method, int $bytes) use ($case): array {
            $body = json_encode(['name' => 'ada', 'blob' => str_repeat('x', max(0, $bytes - 26))], JSON_THROW_ON_ERROR);

            return $case('json', [
                'method' => $method,
                'body' => $body,
                'json' => json_decode($body, true),
                'n' => $bytes > 20_000 ? 5_000 : 20_000,
            ]);
        };

        $cases = [];
        foreach (['empty', 'hello', 'param', 'routes20', 'routes200', 'miss20', 'controller', 'middleware', 'json', 'full'] as $s) {
            $cases[$s] = $case($s);
        }

        // Connections: the server pinned to CPUs 0-3 and oha to 4-5, so the load generator never takes the server's
        // CPU time. Hello also runs without a framework (raw), the floor of the server itself.
        foreach ([1 => 5_000, 4 => 20_000, 16 => 20_000, 64 => 20_000, 256 => 20_000] as $c => $n) {
            $cases["pin-hello-c{$c}"] = $case('hello', ['c' => $c, 'n' => $n, 'pinned' => true, 'raw' => true]);
        }

        foreach ([1 => 5_000, 16 => 20_000, 64 => 20_000] as $c => $n) {
            $cases["pin-full-c{$c}"] = $case('full', ['c' => $c, 'n' => $n, 'pinned' => true]);
        }

        $cases['post-64'] = $echo('POST', 64);
        $cases['post-1k'] = $echo('POST', 1_024);
        $cases['post-16k'] = $echo('POST', 16_384);
        $cases['post-100k'] = $echo('POST', 102_400);
        $cases['put-1k'] = $echo('PUT', 1_024);
        $cases['patch-1k'] = $echo('PATCH', 1_024);
        $cases['delete-1k'] = $echo('DELETE', 1_024);

        foreach ([10 => 20_000, 100 => 20_000, 1_000 => 5_000] as $items => $n) {
            $cases["list-{$items}"] = $case('list', [
                'uri' => "/items/{$items}",
                'json' => ['items' => Items::make($items)],
                'n' => $n,
            ]);
        }

        $cases['slow-c1'] = $case('slow', ['c' => 1, 'n' => 400]);
        $cases['slow'] = $case('slow', ['n' => 2_000]);
        $cases['slow-c64'] = $case('slow', ['c' => 64, 'n' => 4_000]);

        return $cases;
    }

    /** GET scenarios measured in-process: a request body cannot be faked in the CLI, and waiting is not CPU. */
    public static function inprocScenarios(): array
    {
        return array_keys(array_filter(
            Scenarios::all(),
            static fn(array $s): bool => $s['method'] === 'GET' && !($s['httpOnly'] ?? false),
        ));
    }

    /**
     * @return list<array{id: string, kind: string, pass: int, fw: string, mode: string, case: string}>
     */
    public static function samples(): array
    {
        $samples = [];
        for ($pass = 1; $pass <= self::PASSES; $pass++) {
            foreach (self::inprocScenarios() as $scenario) {
                foreach (['worker', 'classic'] as $mode) {
                    foreach (self::FRAMEWORKS as $fw) {
                        $samples[] = self::sample('inproc', $pass, $fw, $mode, $scenario);
                    }
                }
            }

            foreach ([...self::RUNTIMES, ...self::TUNED_RUNTIMES] as $runtime) {
                foreach (self::httpCases() as $key => $case) {
                    $fws = self::frameworksFor($case, self::isTuned($runtime));
                    if (!self::isTuned($runtime) && in_array($key, self::AA_CASES, true)) {
                        $fws[] = self::AA;
                    }

                    foreach ($fws as $fw) {
                        $samples[] = self::sample('http', $pass, $fw, $runtime, $key);
                    }
                }
            }
        }

        return $samples;
    }

    /**
     * The frameworks a case runs on: raw (no framework) only where a case asks for the server's own floor, and never
     * tuned (there is nothing of it to tune).
     *
     * @return list<string>
     */
    public static function frameworksFor(array $case, bool $tuned = false): array
    {
        return ($case['raw'] ?? false) && !$tuned ? [...self::FRAMEWORKS, 'raw'] : self::FRAMEWORKS;
    }

    /** The app a sample's framework id builds: the A/A twin builds Plumber's. */
    public static function appOf(string $fw): string
    {
        return $fw === self::AA ? 'plumber' : $fw;
    }

    public static function isTuned(string $runtime): bool
    {
        return str_ends_with($runtime, '-tuned');
    }

    /** The server shape of a runtime id: worker or classic. */
    public static function shape(string $runtime): string
    {
        return explode('-', $runtime, 2)[0];
    }

    public static function resultFile(string $id): string
    {
        return __DIR__ . '/../results/' . $id . '.json';
    }

    /** @return array{id: string, kind: string, pass: int, fw: string, mode: string, case: string} */
    private static function sample(string $kind, int $pass, string $fw, string $mode, string $case): array
    {
        return [
            'id' => "p{$pass}~{$kind}~{$mode}~{$case}~{$fw}",
            'kind' => $kind,
            'pass' => $pass,
            'fw' => $fw,
            'mode' => $mode,
            'case' => $case,
        ];
    }
}

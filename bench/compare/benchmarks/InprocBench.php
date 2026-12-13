<?php

declare(strict_types=1);

namespace Bench\Benchmarks;

use Bench\Plan;
use Bench\Scenarios;
use Generator;
use PhpBench\Attributes as Bench;
use RuntimeException;

/**
 * One whole GET request in-process (globals → request → middleware → routing → handler → JSON → emitter), per
 * framework and scenario, with PHPBench: every iteration runs in a fresh PHP process, so its peak memory belongs to
 * that variant alone.
 *
 *   worker  - the app is built once (in setUp) and serves every revolution: FrankenPHP worker mode
 *   classic - every revolution builds the app and serves one request: php-fpm, minus loading the classes
 *   boot    - building the app alone
 *   once    - one build and one request, for the memory a php-fpm request takes
 *   nothing - an empty revolution: the memory and time of PHPBench itself, subtracted by report.php
 */
#[Bench\BeforeMethods('setUp')]
#[Bench\OutputTimeUnit('microseconds', precision: 2)]
#[Bench\Iterations(10)]
#[Bench\Revs(2_000)]
#[Bench\Warmup(1)]
final class InprocBench
{
    /** @var array{build: \Closure(string): object, run: \Closure(object): void} */
    private array $adapter;

    private object $app;

    private string $scenario;

    private bool $flight = false;

    /** @return Generator<string, array{fw: string, scenario: string}> */
    public function variants(): Generator
    {
        foreach (Plan::FRAMEWORKS as $fw) {
            foreach (Plan::inprocScenarios() as $scenario) {
                yield "{$fw} {$scenario}" => ['fw' => $fw, 'scenario' => $scenario];
            }
        }
    }

    /** @param array{fw?: string, scenario?: string} $params */
    public function setUp(array $params): void
    {
        if (!isset($params['fw'], $params['scenario'])) {
            return; // benchNothing
        }

        $spec = Scenarios::all()[$params['scenario']];
        $_SERVER = [
            'REQUEST_METHOD' => $spec['method'],
            'REQUEST_URI' => $spec['uri'],
        ] + json_decode((string) file_get_contents(__DIR__ . '/../fixtures/server.json'), true, flags: JSON_THROW_ON_ERROR);

        $this->adapter = require __DIR__ . "/../apps/{$params['fw']}.php";
        $this->scenario = $params['scenario'];
        $this->flight = $params['fw'] === 'flight';
        $this->app = ($this->adapter['build'])($this->scenario);

        // The answer is checked before anything is timed: a framework that fails is not fast.
        http_response_code(200);
        ob_start();
        ($this->adapter['run'])($this->app);
        $body = (string) ob_get_clean();
        $status = http_response_code();
        if ($status !== $spec['status'] || ($spec['json'] !== null && json_decode($body, true) !== $spec['json'])) {
            throw new RuntimeException("{$params['fw']} {$this->scenario}: answered {$status} {$body}");
        }
    }

    #[Bench\ParamProviders('variants')]
    public function benchWorker(): void
    {
        ob_start();
        ($this->adapter['run'])($this->app);
        ob_end_clean();
    }

    #[Bench\ParamProviders('variants')]
    public function benchClassic(): void
    {
        ob_start();
        ($this->adapter['run'])(($this->adapter['build'])($this->scenario));
        ob_end_clean();
        $this->reset();
    }

    #[Bench\ParamProviders('variants')]
    public function benchBoot(): void
    {
        ($this->adapter['build'])($this->scenario);
        $this->reset();
    }

    #[Bench\ParamProviders('variants')]
    #[Bench\Revs(1)]
    #[Bench\Iterations(3)]
    #[Bench\Warmup(0)]
    public function benchOnce(): void
    {
        $this->benchClassic();
    }

    public function benchNothing(): void {}

    /**
     * Flight's Engine stacks an error and an exception handler per instance; php-fpm would throw them away with the
     * process, a loop of builds would pile them up.
     */
    private function reset(): void
    {
        if ($this->flight) {
            restore_error_handler();
            restore_exception_handler();
        }
    }
}

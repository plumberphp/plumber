<?php

declare(strict_types=1);

use NandorDudas\Plumber\Http\Factory\HttpFactory;
use NandorDudas\Plumber\Runtime\Contract\RuntimeInterface;
use NandorDudas\Plumber\Runtime\FrankenPhpWorkerRuntime;
use NandorDudas\Plumber\Runtime\Internal\LastResort;
use NandorDudas\Plumber\Runtime\SapiEmitter;
use NandorDudas\Plumber\Runtime\SapiRuntime;
use NandorDudas\Plumber\Tests\Support\CallbackHandler;
use NandorDudas\Plumber\Tests\Support\ErrorLog;
use NandorDudas\Plumber\Tests\Support\FakeEmitter;
use Psr\Http\Message\ServerRequestInterface;

// Test double for the FrankenPHP SAPI function (see stubs/frankenphp.php): runs the callback while the budget
// lasts, then reports that the worker is being stopped. State lives in $GLOBALS['plumber_frankenphp'].
if (!function_exists('frankenphp_handle_request')) {
    function frankenphp_handle_request(callable $callback): bool
    {
        $state = &$GLOBALS['plumber_frankenphp'];
        ++$state['calls'];

        if ($state['budget'] <= 0) {
            return false;
        }

        --$state['budget'];
        $callback();

        return true;
    }
}

/**
 * ErrorLog::capture() that also tolerates the CLI's "http_response_code() has no effect" warning: an earlier test's
 * emitter already called header('HTTP/...'), and the process keeps that status line. A real request has no such past.
 */
function plumberCaptureServing(Closure $work): string
{
    set_error_handler(
        static fn(int $no, string $message): bool => str_contains($message, 'http_response_code()'),
        E_WARNING,
    );

    try {
        return ErrorLog::capture($work);
    } finally {
        restore_error_handler();
    }
}

beforeEach(function (): void {
    $this->server = $_SERVER;
    $this->get = $_GET;
    $GLOBALS['plumber_frankenphp'] = ['calls' => 0, 'budget' => 0];
    $_SERVER = [
        'REQUEST_METHOD' => 'POST',
        'REQUEST_URI' => '/things?page=2',
        'HTTP_HOST' => 'example.test',
        'SERVER_PROTOCOL' => 'HTTP/1.1',
        'HTTP_X_TEST' => 'yes',
    ];
    $_GET = ['page' => '2'];
});

afterEach(function (): void {
    $_SERVER = $this->server;
    $_GET = $this->get;
    unset($GLOBALS['plumber_frankenphp']);
});

describe('LastResort', function (): void {
    it('runs the callback', function (): void {
        $ran = false;
        LastResort::serve(function () use (&$ran): void {
            $ran = true;
        });

        expect($ran)->toBeTrue();
    });

    it('logs what escapes on one line instead of throwing', function (): void {
        $log = plumberCaptureServing(static function (): void {
            LastResort::serve(static fn() => throw new LogicException("bad\nthing"));
        });

        expect($log)->toContain('[plumber] LogicException: bad\nthing in ')
            ->and(substr_count($log, "\n"))->toBe(1);
    });

    it('catches Errors too', function (): void {
        $log = plumberCaptureServing(static function (): void {
            LastResort::serve(static fn() => throw new TypeError('wrong'));
        });

        expect($log)->toContain('TypeError: wrong');
    });

    it('leaves the response alone once headers are sent', function (): void {
        $script = <<<'PHP'
            require $argv[1];
            echo 'early output';
            NandorDudas\Plumber\Runtime\Internal\LastResort::serve(static fn() => throw new RuntimeException('late'));
            echo '|survived';
            PHP;
        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        $process = proc_open(
            [PHP_BINARY, '-d', 'output_buffering=0', '-d', 'display_errors=1', '-d', 'log_errors=0', '-r', $script, $autoload],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        proc_close($process);

        expect($out)->toBe('early output|survived') // no "Cannot modify header" warning
            ->and($err)->toContain('[plumber] RuntimeException: late');
    });
});

describe('SapiRuntime', function (): void {
    it('is a runtime', function (): void {
        expect(new SapiRuntime())->toBeInstanceOf(RuntimeInterface::class);
    });

    it('builds the request from the globals, handles it, emits the response', function (): void {
        $handler = new CallbackHandler();
        $emitter = new FakeEmitter();

        new SapiRuntime(emitter: $emitter)->run($handler);

        expect($handler->requests)->toHaveCount(1);
        $request = $handler->last();
        expect($request->getMethod())->toBe('POST')
            ->and($request->getUri()->getPath())->toBe('/things')
            ->and($request->getQueryParams())->toBe(['page' => '2'])
            ->and($request->getHeaderLine('X-Test'))->toBe('yes');
        expect($emitter->emitted)->toHaveCount(1)
            ->and((string) $emitter->emitted[0]->getBody())->toBe('ok');
    });

    it('writes the body through the real emitter', function (): void {
        ob_start();
        new SapiRuntime(emitter: new SapiEmitter())->run(new CallbackHandler());
        $output = ob_get_clean();

        expect($output)->toBe('ok');
    });

    it('survives a failing handler and logs it', function (): void {
        $emitter = new FakeEmitter();
        $handler = new CallbackHandler(static fn() => throw new RuntimeException('pipeline broke'));

        $log = plumberCaptureServing(static function () use ($handler, $emitter): void {
            new SapiRuntime(emitter: $emitter)->run($handler);
        });

        expect($emitter->emitted)->toBe([])
            ->and($log)->toContain('RuntimeException: pipeline broke');
    });

    it('survives a failing emitter', function (): void {
        $emitter = new class implements NandorDudas\Plumber\Runtime\Contract\EmitterInterface {
            public function emit(Psr\Http\Message\ResponseInterface $response): void
            {
                throw new RuntimeException('headers already sent');
            }
        };

        $log = plumberCaptureServing(static function () use ($emitter): void {
            new SapiRuntime(emitter: $emitter)->run(new CallbackHandler());
        });

        expect($log)->toContain('headers already sent');
    });
});

describe('FrankenPhpWorkerRuntime', function (): void {
    it('is a runtime', function (): void {
        expect(new FrankenPhpWorkerRuntime())->toBeInstanceOf(RuntimeInterface::class);
    });

    it('serves requests until FrankenPHP stops the worker', function (): void {
        $GLOBALS['plumber_frankenphp']['budget'] = 3;
        $handler = new CallbackHandler();
        $emitter = new FakeEmitter();

        new FrankenPhpWorkerRuntime(emitter: $emitter)->run($handler);

        expect($handler->requests)->toHaveCount(3)
            ->and($emitter->emitted)->toHaveCount(3)
            ->and($GLOBALS['plumber_frankenphp']['calls'])->toBe(4); // the fourth call returned false
    });

    it('builds every request from the globals as they are at that moment', function (): void {
        $GLOBALS['plumber_frankenphp']['budget'] = 2;
        $seen = [];
        $handler = new CallbackHandler(function (ServerRequestInterface $request) use (&$seen) {
            $seen[] = $request->getUri()->getPath();
            $_SERVER['REQUEST_URI'] = '/second';

            return new HttpFactory()->createResponse(200);
        });

        new FrankenPhpWorkerRuntime(emitter: new FakeEmitter())->run($handler);

        expect($seen)->toBe(['/things', '/second']);
    });

    it('stops after maxRequests, or when the worker is stopped if there is no limit', function (int $max, int $handled, int $calls): void {
        $GLOBALS['plumber_frankenphp']['budget'] = 10;
        $handler = new CallbackHandler();

        new FrankenPhpWorkerRuntime(maxRequests: $max, emitter: new FakeEmitter())->run($handler);

        expect($handler->requests)->toHaveCount($handled)
            ->and($GLOBALS['plumber_frankenphp']['calls'])->toBe($calls);
    })->with([
        'one' => [1, 1, 1],
        'three' => [3, 3, 3],
        'unlimited (0) runs until stopped' => [0, 10, 11],
        'negative counts as unlimited' => [-5, 10, 11],
    ]);

    it('stops at the end of the budget even below maxRequests', function (): void {
        $GLOBALS['plumber_frankenphp']['budget'] = 2;
        $handler = new CallbackHandler();

        new FrankenPhpWorkerRuntime(maxRequests: 100, emitter: new FakeEmitter())->run($handler);

        expect($handler->requests)->toHaveCount(2);
    });

    it('keeps the worker going when a request fails', function (): void {
        $GLOBALS['plumber_frankenphp']['budget'] = 3;
        $emitter = new FakeEmitter();
        $handler = new CallbackHandler(static function (ServerRequestInterface $request) {
            static $call = 0;

            if (++$call === 2) {
                throw new RuntimeException('second request broke');
            }

            return new HttpFactory()->createResponse(200);
        });

        $log = plumberCaptureServing(static function () use ($handler, $emitter): void {
            new FrankenPhpWorkerRuntime(emitter: $emitter)->run($handler);
        });

        expect($handler->requests)->toHaveCount(3)
            ->and($emitter->emitted)->toHaveCount(2)
            ->and($log)->toContain('RuntimeException: second request broke');
    });
});

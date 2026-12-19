<?php

declare(strict_types=1);

use Plumber\FrankenPhp\FrankenPhpWorkerRuntime;
use Plumber\FrankenPhp\Tests\Support\CallbackHandler;
use Plumber\FrankenPhp\Tests\Support\ErrorLog;
use Plumber\FrankenPhp\Tests\Support\FakeEmitter;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Runtime\Contract\EmitterInterface;
use Plumber\Runtime\Contract\RuntimeInterface;
use Psr\Http\Message\ResponseInterface;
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
function frankenphpCaptureServing(Closure $work): string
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

    it('hands the handler the request built from the globals and emits exactly the response it returns', function (): void {
        $GLOBALS['plumber_frankenphp']['budget'] = 1;
        $response = new HttpFactory()->createResponse(201);
        $handler = new CallbackHandler(static fn(ServerRequestInterface $request): ResponseInterface => $response);
        $emitter = new FakeEmitter();

        new FrankenPhpWorkerRuntime(emitter: $emitter)->run($handler);

        $request = $handler->last();
        expect($request->getMethod())->toBe('POST')
            ->and($request->getUri()->getPath())->toBe('/things')
            ->and($request->getQueryParams())->toBe(['page' => '2'])
            ->and($request->getHeaderLine('X-Test'))->toBe('yes')
            ->and($emitter->emitted)->toHaveCount(1)
            ->and($emitter->emitted[0])->toBe($response);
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
    ]);

    it('refuses a negative maxRequests instead of silently never recycling', function (): void {
        expect(static fn() => new FrankenPhpWorkerRuntime(maxRequests: -1))
            ->toThrow(InvalidArgumentException::class, 'maxRequests must be 0 (no limit) or a positive number');
    });

    it('stops at the end of the budget even below maxRequests', function (): void {
        $GLOBALS['plumber_frankenphp']['budget'] = 2;
        $handler = new CallbackHandler();

        new FrankenPhpWorkerRuntime(maxRequests: 100, emitter: new FakeEmitter())->run($handler);

        expect($handler->requests)->toHaveCount(2);
    });

    it('keeps the worker going when a request fails, answers it with a 500 and still counts it', function (): void {
        $GLOBALS['plumber_frankenphp']['budget'] = 10;
        $emitter = new FakeEmitter();
        $handler = new CallbackHandler(static function (ServerRequestInterface $request) {
            static $call = 0;

            if (++$call === 2) {
                throw new RuntimeException('second request broke');
            }

            return new HttpFactory()->createResponse(200);
        });

        $log = frankenphpCaptureServing(static function () use ($handler, $emitter): void {
            http_response_code(200);
            new FrankenPhpWorkerRuntime(maxRequests: 3, emitter: $emitter)->run($handler);
        });

        expect($handler->requests)->toHaveCount(3)
            ->and($emitter->emitted)->toHaveCount(2)
            ->and($log)->toContain('RuntimeException: second request broke')
            ->and(http_response_code())->toBe(500);
    });

    it('keeps the worker going when the emitter fails', function (): void {
        $GLOBALS['plumber_frankenphp']['budget'] = 3;
        $handler = new CallbackHandler();
        $emitter = new class implements EmitterInterface {
            public int $calls = 0;

            public function emit(ResponseInterface $response): void
            {
                if (++$this->calls === 2) {
                    throw new LogicException('second emit broke');
                }
            }
        };

        $log = frankenphpCaptureServing(static function () use ($handler, $emitter): void {
            http_response_code(200);
            new FrankenPhpWorkerRuntime(emitter: $emitter)->run($handler);
        });

        expect($handler->requests)->toHaveCount(3)
            ->and($emitter->calls)->toBe(3)
            ->and($log)->toContain('LogicException: second emit broke')
            ->and(http_response_code())->toBe(500);
    });

    it('logs a failure outside the app through the logger run() is given, not error_log()', function (): void {
        $GLOBALS['plumber_frankenphp']['budget'] = 1;
        $handler = new CallbackHandler(static fn() => throw new RuntimeException('pipeline down'));
        $logger = new class extends Psr\Log\AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->messages[] = "{$level}: " . strtr((string) $message, ['{message}' => $context['message'] ?? '']);
            }
        };

        $log = frankenphpCaptureServing(static function () use ($handler, $logger): void {
            new FrankenPhpWorkerRuntime(emitter: new FakeEmitter())->run($handler, $logger);
        });

        expect($logger->messages)
            ->toHaveCount(1)
            ->and($logger->messages[0])
            ->toContain('critical')
            ->toContain('pipeline down')
            ->and($log)
            ->toBe('');
    });

    it('keeps the worker going when the request cannot be built', function (): void {
        $GLOBALS['plumber_frankenphp']['budget'] = 2;
        $emitter = new FakeEmitter();
        $handler = new CallbackHandler(static function (ServerRequestInterface $request) {
            $_SERVER = 'not an array'; // makes building the next request throw; afterEach restores the globals

            return new HttpFactory()->createResponse(200);
        });

        $log = frankenphpCaptureServing(static function () use ($handler, $emitter): void {
            http_response_code(200);
            new FrankenPhpWorkerRuntime(emitter: $emitter)->run($handler);
        });

        expect($handler->requests)->toHaveCount(1)
            ->and($emitter->emitted)->toHaveCount(1)
            ->and($log)->toContain('TypeError')
            ->and(http_response_code())->toBe(500)
            ->and($GLOBALS['plumber_frankenphp']['calls'])->toBe(3); // the worker kept asking for requests
    });

    it('says what to do when run outside a FrankenPHP worker', function (): void {
        // A subprocess: this file defines the frankenphp_handle_request() double for the whole test process.
        $script = <<<'PHP'
            require $argv[1];
            $handler = new class implements Psr\Http\Server\RequestHandlerInterface {
                public function handle(Psr\Http\Message\ServerRequestInterface $request): Psr\Http\Message\ResponseInterface
                {
                    throw new RuntimeException('must not be reached');
                }
            };

            try {
                new Plumber\FrankenPhp\FrankenPhpWorkerRuntime()->run($handler);
            } catch (Throwable $e) {
                echo $e::class, '|', $e->getMessage();
            }
            PHP;
        $autoload = dirname(__DIR__, levels: 4) . '/vendor/autoload.php';
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-r', $script, $autoload],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $out = (string) stream_get_contents($pipes[1]);
        proc_close($process);

        expect($out)->toStartWith(LogicException::class . '|')
            ->and($out)->toContain('FrankenPHP loads as a worker')
            ->and($out)->toContain('Plumber\Runtime\SapiRuntime');
    });

    it('collects reference cycles after every request', function (): void {
        $GLOBALS['plumber_frankenphp']['budget'] = 1;
        $leak = null;
        $handler = new CallbackHandler(static function (ServerRequestInterface $request) use (&$leak) {
            $cycle = new stdClass();
            $cycle->self = $cycle;
            $leak = WeakReference::create($cycle);

            return new HttpFactory()->createResponse(200);
        });

        new FrankenPhpWorkerRuntime(maxRequests: 1, emitter: new FakeEmitter())->run($handler);

        expect($leak)->toBeInstanceOf(WeakReference::class)
            ->and($leak->get())->toBeNull();
    });
});

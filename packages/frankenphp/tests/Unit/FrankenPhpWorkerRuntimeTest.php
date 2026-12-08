<?php

declare(strict_types=1);

use NandorDudas\Plumber\FrankenPhp\FrankenPhpWorkerRuntime;
use NandorDudas\Plumber\FrankenPhp\Tests\Support\CallbackHandler;
use NandorDudas\Plumber\FrankenPhp\Tests\Support\ErrorLog;
use NandorDudas\Plumber\FrankenPhp\Tests\Support\FakeEmitter;
use NandorDudas\Plumber\Http\Factory\HttpFactory;
use NandorDudas\Plumber\Runtime\Contract\RuntimeInterface;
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

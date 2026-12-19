<?php

declare(strict_types=1);

use Plumber\Http\Factory\HttpFactory;
use Plumber\Runtime\Contract\RuntimeInterface;
use Plumber\Runtime\LastResort;
use Plumber\Runtime\SapiEmitter;
use Plumber\Runtime\SapiRuntime;
use Plumber\Tests\Support\CallbackHandler;
use Plumber\Tests\Support\Cgi;
use Plumber\Tests\Support\ErrorLog;
use Plumber\Tests\Support\FakeEmitter;
use Plumber\Tests\Support\RecordingLogger;
use Psr\Http\Message\ServerRequestInterface;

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

    it('logs through the given logger, not error_log()', function (): void {
        $logger = new RecordingLogger();
        $failure = new LogicException("bad\nthing");

        $log = plumberCaptureServing(static function () use ($logger, $failure): void {
            LastResort::serve(static fn() => throw $failure, $logger);
        });

        expect($log)->toBe('')
            ->and($logger->records)->toHaveCount(1)
            ->and($logger->records[0]['level'])->toBe('critical')
            ->and($logger->records[0]['context']['exception'])->toBe($failure);
    });

    it('falls back to error_log() when the logger fails too', function (): void {
        $log = plumberCaptureServing(static function (): void {
            LastResort::serve(static fn() => throw new LogicException('first'), new RecordingLogger(failing: true));
        });

        expect($log)->toContain('[plumber] LogicException: first in ');
    });

    it('hands the runtime its logger', function (): void {
        $logger = new RecordingLogger();
        $runtime = new SapiRuntime(emitter: new FakeEmitter());

        plumberCaptureServing(static function () use ($runtime, $logger): void {
            $runtime->run(new CallbackHandler(static fn() => throw new RuntimeException('down')), $logger);
        });

        expect($logger->records)->toHaveCount(1);
    });

    it('catches Errors too', function (): void {
        $log = plumberCaptureServing(static function (): void {
            LastResort::serve(static fn() => throw new TypeError('wrong'));
        });

        expect($log)->toContain('TypeError: wrong');
    });

    it('answers 500 when nothing has been sent yet', function (): void {
        [$headers, $body] = Cgi::run(dirname(__DIR__, 2) . '/Support/fail.php');

        expect($headers)->toContain('Status: 500 Internal Server Error')->and($body)->toBe('survived');
    });

    it('answers a clean 500 when the emitter fails on an unreadable body, dropping the handler headers', function (): void {
        [$headers, $body] = Cgi::run(dirname(__DIR__, 2) . '/Support/fail.php', ['WRITE_ONLY_BODY' => '1']);

        expect($headers)->toContain('Status: 500 Internal Server Error')
            ->and(implode("\n", $headers))->not->toContain('Set-Cookie')
            ->and($body)->toBe('survived');
    });

    it('keeps the status once the response has started', function (): void {
        [$headers, $body] = Cgi::run(dirname(__DIR__, 2) . '/Support/fail.php', ['EARLY_OUTPUT' => '1']);

        expect(array_filter($headers, static fn(string $line): bool => str_starts_with($line, 'Status:')))->toBe([])
            ->and($body)->toBe('early|survived');
    });

    it('leaves the response alone once headers are sent', function (): void {
        $script = <<<'PHP'
            require $argv[1];
            echo 'early output';
            Plumber\Runtime\LastResort::serve(static fn() => throw new RuntimeException('late'));
            echo '|survived';
            PHP;
        $autoload = dirname(__DIR__, 5) . '/vendor/autoload.php';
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
        $emitter = new class implements Plumber\Runtime\Contract\EmitterInterface {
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

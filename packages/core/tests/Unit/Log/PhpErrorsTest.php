<?php

declare(strict_types=1);

use Plumber\Log\Internal\PhpErrors;
use Plumber\Tests\Support\RecordingLogger;
use Plumber\Tests\Support\TestApp;

describe('PhpErrors', function (): void {
    // The test runner narrows error_reporting; the handlers must see the real default.
    $previous = null;
    beforeEach(function () use (&$previous): void {
        $previous = error_reporting(E_ALL);
    });
    afterEach(function () use (&$previous): void {
        error_reporting($previous);
    });

    it('turns a warning into an ErrorException', function (): void {
        $errors = new PhpErrors(new RecordingLogger());

        try {
            $errors->handleError(E_WARNING, 'boom', '/a.php', 7);
            $this->fail('expected an ErrorException');
        } catch (ErrorException $e) {
            expect($e->getMessage())
                ->toBe('boom')
                ->and($e->getSeverity())
                ->toBe(E_WARNING)
                ->and($e->getFile())
                ->toBe('/a.php')
                ->and($e->getLine())
                ->toBe(7);
        }
    });

    it('logs a deprecation and lets the request go on', function (int $severity): void {
        $logger = new RecordingLogger();

        expect(new PhpErrors($logger)->handleError($severity, 'old', '/a.php', 3))
            ->toBeTrue()
            ->and($logger->records)
            ->toHaveCount(1)
            ->and($logger->records[0]['level'])
            ->toBe('warning')
            ->and($logger->records[0]['context'])
            ->toBe(['message' => 'old', 'file' => '/a.php', 'line' => 3]);
    })->with([E_DEPRECATED, E_USER_DEPRECATED]);

    it('leaves a masked or silenced error to PHP', function (): void {
        $logger = new RecordingLogger();
        $previous = error_reporting(E_ALL & ~E_WARNING);

        try {
            expect(new PhpErrors($logger)->handleError(E_WARNING, 'quiet', '/a.php', 1))
                ->toBeFalse()
                ->and($logger->records)
                ->toBe([]);
        } finally {
            error_reporting($previous);
        }
    });

    it('logs an uncaught exception as critical', function (): void {
        $logger = new RecordingLogger();
        $failure = new RuntimeException('late');

        new PhpErrors($logger)->handleException($failure);

        expect($logger->records)
            ->toHaveCount(1)
            ->and($logger->records[0]['level'])
            ->toBe('critical')
            ->and($logger->records[0]['context']['exception'])
            ->toBe($failure);
    });

    it('logs a fatal error and ignores everything else', function (): void {
        $logger = new RecordingLogger();
        $errors = new PhpErrors($logger);

        $errors->handleFatal(null);
        $errors->handleFatal(['type' => E_WARNING, 'message' => 'meh', 'file' => '/a.php', 'line' => 1]);
        expect($logger->records)->toBe([]);

        $errors->handleFatal(['type' => E_ERROR, 'message' => 'Out of memory', 'file' => '/a.php', 'line' => 9]);
        expect($logger->records)
            ->toHaveCount(1)
            ->and($logger->records[0]['level'])
            ->toBe('critical')
            ->and($logger->records[0]['context']['message'])
            ->toBe('Out of memory');
    });

    it('installs through App::run() and a warning becomes a logged 500', function (): void {
        $logger = new RecordingLogger();
        $app = TestApp::make($logger);

        try {
            $app->get('/x', static fn() => trigger_error('bad value', E_USER_WARNING));
            $app->run(new class implements Plumber\Runtime\Contract\RuntimeInterface {
                #[Override]
                public function run(
                    Psr\Http\Server\RequestHandlerInterface $handler,
                    ?Psr\Log\LoggerInterface $logger = null,
                ): void {}
            });

            $response = $app->handle(Plumber\Tests\Support\Requests::make('GET', '/x'));

            expect($response->getStatusCode())
                ->toBe(500)
                ->and($logger->records[0]['context']['exception'])
                ->toBeInstanceOf(ErrorException::class);
        } finally {
            restore_error_handler();
            restore_exception_handler();
        }
    });
});

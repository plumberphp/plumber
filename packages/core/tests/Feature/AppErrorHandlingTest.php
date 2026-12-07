<?php

declare(strict_types=1);

use NandorDudas\Plumber\App;
use NandorDudas\Plumber\Container\Container;
use NandorDudas\Plumber\Http\Exception\HttpException;
use NandorDudas\Plumber\Http\Factory\HttpFactory;
use NandorDudas\Plumber\Tests\Support\ErrorLog;
use NandorDudas\Plumber\Tests\Support\RecordingLogger;
use NandorDudas\Plumber\Tests\Support\Requests;
use NandorDudas\Plumber\Tests\Support\TestApp;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

describe('HttpException', function (): void {
    it('answers with its status, message and headers, without logging', function (int $status): void {
        $logger = new RecordingLogger();
        $app = TestApp::make($logger);
        $app->get('/x', static fn() => throw new HttpException($status, 'Nope', ['X-Reason' => 'because']));

        $response = $app->handle(Requests::make('GET', '/x'));

        expect($response->getStatusCode())->toBe($status)
            ->and($response->getHeaderLine('X-Reason'))->toBe('because')
            ->and($response->getHeaderLine('Content-Type'))->toBe('application/json')
            ->and(Requests::decode($response))->toBe(['error' => 'Nope'])
            ->and($logger->records)->toBe([]);
    })->with([400, 401, 403, 404, 409, 422, 429, 503]);

    it('uses the standard reason when no message is given', function (): void {
        $app = TestApp::make();
        $app->get('/x', static fn() => throw new HttpException(403));

        expect(Requests::decode($app->handle(Requests::make('GET', '/x'))))->toBe(['error' => 'Forbidden']);
    });
});

describe('unexpected exceptions', function (): void {
    it('answers 500 JSON without the message and logs the exception', function (): void {
        $logger = new RecordingLogger();
        $app = TestApp::make($logger);
        $failure = new RuntimeException('db password is hunter2');
        $app->post('/orders', static fn() => throw $failure);

        $response = $app->handle(Requests::make('POST', '/orders'));

        expect($response->getStatusCode())->toBe(500)
            ->and($response->getHeaderLine('Content-Type'))->toBe('application/json')
            ->and((string) $response->getBody())->toBe('{"error":"Internal Server Error"}')
            ->and($logger->at('error'))->toHaveCount(1)
            ->and($logger->records[0]['context']['exception'])->toBe($failure)
            ->and($logger->records[0]['context']['method'])->toBe('POST')
            ->and($logger->records[0]['context']['path'])->toBe('/orders');
    });

    it('also catches Errors', function (): void {
        $logger = new RecordingLogger();
        $app = TestApp::make($logger);
        $app->get('/x', static fn(): never => throw new TypeError('bad type'));

        expect($app->handle(Requests::make('GET', '/x'))->getStatusCode())->toBe(500)
            ->and($logger->records)->toHaveCount(1);
    });

    it('logs through the default ErrorLogger when none is bound', function (): void {
        $app = new App();
        $app->get('/x', static fn() => throw new RuntimeException("oops\nforged"));

        $response = null;
        $log = ErrorLog::capture(function () use ($app, &$response): void {
            $response = $app->handle(Requests::make('GET', '/x'));
        });

        expect($response->getStatusCode())->toBe(500)
            ->and($log)->toContain('[error] GET /x failed: oops\nforged')
            ->and($log)->toContain('RuntimeException: oops\nforged');
    });

    it('answers a bare 500 when logging and the responder both fail', function (): void {
        $container = new Container();
        $container->instance(LoggerInterface::class, new RecordingLogger(failing: true));
        $container->instance(ResponseFactoryInterface::class, new class implements ResponseFactoryInterface {
            private bool $armed = false;

            public function createResponse(int $code = 200, string $reasonPhrase = ''): ResponseInterface
            {
                if ($this->armed) {
                    throw new RuntimeException('factory broke');
                }

                return new HttpFactory()->createResponse($code, $reasonPhrase);
            }

            public function arm(): void
            {
                $this->armed = true;
            }
        });
        $app = new App($container);
        $app->get('/x', static function () use ($container): never {
            $container->get(ResponseFactoryInterface::class)->arm();

            throw new RuntimeException('boom');
        });

        $response = null;
        $log = ErrorLog::capture(function () use ($app, &$response): void {
            $response = $app->handle(Requests::make('GET', '/x'));
        });

        expect($response->getStatusCode())->toBe(500)
            ->and($response->getHeaderLine('Content-Type'))->toBe('text/plain; charset=utf-8')
            ->and((string) $response->getBody())->toBe('Internal Server Error')
            ->and($log)->toContain('[plumber] rendering an error failed');
    });
});

describe('debug mode', function (): void {
    it('adds the exception details to a 500', function (): void {
        $app = TestApp::make(debug: true);
        $app->get('/x', static fn() => throw new RuntimeException('visible in debug'));

        $body = Requests::decode($app->handle(Requests::make('GET', '/x')));

        expect($body['error'])->toBe('Internal Server Error')
            ->and($body['exception']['class'])->toBe(RuntimeException::class)
            ->and($body['exception']['message'])->toBe('visible in debug')
            ->and($body['exception']['file'])->toEndWith('AppErrorHandlingTest.php')
            ->and($body['exception']['line'])->toBeInt()
            ->and($body['exception']['trace'])->toBeArray();
    });

    it('adds them to a 404 as well', function (): void {
        $app = TestApp::make(debug: true);
        $app->get('/x', static fn() => 'x');

        $body = Requests::decode($app->handle(Requests::make('GET', '/nope')));

        expect($body['error'])->toBe('Not Found')
            ->and($body['exception']['class'])->toBe(HttpException::class);
    });

    it('is off by default', function (): void {
        $app = TestApp::make();
        $app->get('/x', static fn() => throw new RuntimeException('secret'));

        $body = Requests::decode($app->handle(Requests::make('GET', '/x')));

        expect($body)->toBe(['error' => 'Internal Server Error']);
    });
});

describe('a misconfigured container', function (): void {
    it('lets the pipeline-building failure escape handle() for the runtime to answer', function (): void {
        $container = new Container();
        $container->set(LoggerInterface::class, static fn() => throw new LogicException('no logger'));
        $app = new App($container);

        expect(fn() => $app->handle(Requests::make('GET', '/')))->toThrow(LogicException::class, 'no logger');
    });
});

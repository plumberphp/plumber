<?php

declare(strict_types=1);

use Plumber\App;
use Plumber\Container\Container;
use Plumber\Http\Exception\HttpException;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Tests\Support\Cgi;
use Plumber\Tests\Support\ErrorLog;
use Plumber\Tests\Support\RecordingLogger;
use Plumber\Tests\Support\Requests;
use Plumber\Tests\Support\TestApp;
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

/**
 * Serves GET / under php-cgi through Support/raw-headers.php: headers set with header() and setcookie(), then the
 * failure named.
 *
 * @return array{list<string>, string} the response headers and body
 */
function plumberFailAfterRawHeaders(string $failure): array
{
    $script = dirname(__DIR__) . '/Support/raw-headers.php';

    return Cgi::run($script, [
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => '/',
        'HTTP_HOST' => 'example.test',
        'SERVER_PROTOCOL' => 'HTTP/1.1',
        // php-cgi runs the script of the environment, not the one of its arguments, once there is a request.
        'SCRIPT_FILENAME' => $script,
        'REDIRECT_STATUS' => '200',
        'FAILURE' => $failure,
    ]);
}

describe('headers set through header() or setcookie() (under php-cgi)', function (): void {
    it('stay off the answer to a failure', function (string $failure, string $status, array $kept): void {
        [$headers] = plumberFailAfterRawHeaders($failure);
        $sent = implode("\n", $headers);

        expect($headers)->toContain($status, ...$kept)
            ->and($sent)->not->toContain('X-Leak')
            ->and($sent)->not->toContain('Set-Cookie')
            ->and($sent)->not->toContain('Location');
    })->with([
        'an exception' => ['exception', 'Status: 500 Internal Server Error', []],
        'an HttpException, which keeps its own headers' => ['http', 'Status: 403 Forbidden', ['X-Own: kept']],
        'a PHP warning' => ['warning', 'Status: 500 Internal Server Error', []],
        'an outer middleware that throws' => ['outer', 'Status: 500 Internal Server Error', []],
        'an exception that escapes the runtime' => ['uncaught', 'Status: 500 Internal Server Error', []],
        'a fatal error' => ['fatal', 'Status: 500 Internal Server Error', []],
    ]);
});

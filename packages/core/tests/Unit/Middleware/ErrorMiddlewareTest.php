<?php

declare(strict_types=1);

use Plumber\Http\Exception\HttpException;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Http\Responder;
use Plumber\Middleware\Internal\ErrorMiddleware;
use Plumber\Tests\Support\CallbackHandler;
use Plumber\Tests\Support\ErrorLog;
use Plumber\Tests\Support\RecordingLogger;
use Plumber\Tests\Support\Requests;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;

function plumberFailingWith(Throwable $e): CallbackHandler
{
    return new CallbackHandler(static fn() => throw $e);
}

/** A response factory that cannot build a response. */
function plumberBrokenResponder(): Responder
{
    $factory = new class implements ResponseFactoryInterface {
        public function createResponse(int $code = 200, string $reasonPhrase = ''): ResponseInterface
        {
            throw new RuntimeException("factory\nbroken");
        }
    };

    return new Responder($factory, new HttpFactory());
}

describe('ErrorMiddleware', function (): void {
    it('passes a successful response through untouched', function (): void {
        $logger = new RecordingLogger();
        $response = new ErrorMiddleware(new Responder(), $logger)->process(Requests::make('GET', '/'), new CallbackHandler());

        expect($response->getStatusCode())->toBe(200)
            ->and((string) $response->getBody())->toBe('ok')
            ->and($logger->records)->toBe([]);
    });

    describe('HttpException', function (): void {
        it('keeps its status, message and headers, and is not logged below 500', function (int $status): void {
            $logger = new RecordingLogger();
            $e = new HttpException($status, 'Custom message', ['Allow' => 'GET, POST', 'X-Thing' => 'yes']);

            $response = new ErrorMiddleware(new Responder(), $logger)->process(Requests::make('GET', '/'), plumberFailingWith($e));

            expect($response->getStatusCode())->toBe($status)
                ->and($response->getHeaderLine('Content-Type'))->toBe('application/json')
                ->and($response->getHeaderLine('Allow'))->toBe('GET, POST')
                ->and($response->getHeaderLine('X-Thing'))->toBe('yes')
                ->and(Requests::decode($response))->toBe(['error' => 'Custom message'])
                ->and($logger->records)->toBe([]);
        })->with([400, 401, 404, 405, 413, 499]);

        it('uses the standard reason as the message by default', function (): void {
            $response = new ErrorMiddleware(new Responder(), new RecordingLogger())
                ->process(Requests::make('GET', '/'), plumberFailingWith(new HttpException(404)));

            expect(Requests::decode($response))->toBe(['error' => 'Not Found']);
        });

        it('does not log a deliberate 5xx', function (): void {
            $logger = new RecordingLogger();

            $response = new ErrorMiddleware(new Responder(), $logger)
                ->process(Requests::make('GET', '/'), plumberFailingWith(new HttpException(503, headers: ['Retry-After' => '5'])));

            expect($response->getStatusCode())->toBe(503)
                ->and($response->getHeaderLine('Retry-After'))->toBe('5')
                ->and($logger->records)->toBe([]);
        });

        it('logs a 5xx that wraps a previous exception', function (): void {
            $logger = new RecordingLogger();
            $cause = new RuntimeException('db down');
            $e = new HttpException(502, 'Bad gateway', previous: $cause);

            $response = new ErrorMiddleware(new Responder(), $logger)->process(Requests::make('GET', '/x'), plumberFailingWith($e));

            expect($response->getStatusCode())->toBe(502)
                ->and($logger->at('error'))->toHaveCount(1)
                ->and($logger->records[0]['context']['exception'])->toBe($e);
        });
    });

    describe('unexpected failures', function (): void {
        it('answers 500 without leaking the message, and logs the failure', function (Throwable $failure): void {
            $logger = new RecordingLogger();

            $response = new ErrorMiddleware(new Responder(), $logger)
                ->process(Requests::make('POST', '/orders?x=1'), plumberFailingWith($failure));

            expect($response->getStatusCode())->toBe(500)
                ->and(Requests::decode($response))->toBe(['error' => 'Internal Server Error'])
                ->and($logger->records)->toHaveCount(1)
                ->and($logger->records[0]['level'])->toBe('error')
                ->and($logger->records[0]['message'])->toBe('{method} {path} failed: {message}')
                ->and($logger->records[0]['context'])->toBe([
                    'method' => 'POST',
                    'path' => '/orders',
                    'message' => $failure->getMessage(),
                    'exception' => $failure,
                ]);
        })->with([
            'exception' => [new RuntimeException('secret detail')],
            'error' => [new TypeError('type problem')],
            'http 500 with cause' => [new HttpException(500, previous: new LogicException('inner'))],
        ]);

        it('treats an HttpException 500 without cause as deliberate', function (): void {
            $logger = new RecordingLogger();

            new ErrorMiddleware(new Responder(), $logger)
                ->process(Requests::make('GET', '/'), plumberFailingWith(new HttpException(500)));

            expect($logger->records)->toBe([]);
        });
    });

    describe('debug mode', function (): void {
        it('adds exception details', function (): void {
            $e = new RuntimeException('visible');

            $body = Requests::decode(
                new ErrorMiddleware(new Responder(), new RecordingLogger(), debug: true)
                    ->process(Requests::make('GET', '/'), plumberFailingWith($e)),
            );

            expect($body['error'])->toBe('Internal Server Error')
                ->and($body['exception']['class'])->toBe(RuntimeException::class)
                ->and($body['exception']['message'])->toBe('visible')
                ->and($body['exception']['file'])->toBe($e->getFile())
                ->and($body['exception']['line'])->toBe($e->getLine())
                ->and($body['exception']['trace'])->toBeArray()->not->toBeEmpty();
        });

        it('adds details to HttpExceptions too', function (): void {
            $body = Requests::decode(
                new ErrorMiddleware(new Responder(), new RecordingLogger(), debug: true)
                    ->process(Requests::make('GET', '/'), plumberFailingWith(new HttpException(404))),
            );

            expect($body['error'])->toBe('Not Found')
                ->and($body['exception']['class'])->toBe(HttpException::class);
        });

        it('stays quiet by default', function (): void {
            $body = Requests::decode(
                new ErrorMiddleware(new Responder(), new RecordingLogger())
                    ->process(Requests::make('GET', '/'), plumberFailingWith(new RuntimeException('x'))),
            );

            expect($body)->not->toHaveKey('exception');
        });
    });

    describe('when rendering the error fails', function (): void {
        $assertBare500 = function (ResponseInterface $response): void {
            expect($response->getStatusCode())->toBe(500)
                ->and($response->getHeaderLine('Content-Type'))->toBe('text/plain; charset=utf-8')
                ->and((string) $response->getBody())->toBe('Internal Server Error');
        };

        it('falls back to a bare 500 when the logger and the responder both fail', function () use ($assertBare500): void {
            $middleware = new ErrorMiddleware(plumberBrokenResponder(), new RecordingLogger(failing: true));
            $response = null;

            $log = ErrorLog::capture(function () use ($middleware, &$response): void {
                $response = $middleware->process(Requests::make('GET', '/'), plumberFailingWith(new RuntimeException("boom\nroot cause")));
            });

            $assertBare500($response);
            // both messages are logged, control characters escaped: one line
            expect($log)->toContain('[plumber] rendering an error failed: logger down\nline two')
                ->and($log)->toContain('the error was RuntimeException: boom\nroot cause in ')
                ->and(substr_count($log, "\n"))->toBe(1);
        });

        it('falls back when only the logger fails', function () use ($assertBare500): void {
            $middleware = new ErrorMiddleware(new Responder(), new RecordingLogger(failing: true));
            $response = null;

            ErrorLog::capture(function () use ($middleware, &$response): void {
                $response = $middleware->process(Requests::make('GET', '/'), plumberFailingWith(new RuntimeException('boom')));
            });

            $assertBare500($response);
        });

        it('falls back when only the responder fails, even for an HttpException', function () use ($assertBare500): void {
            $middleware = new ErrorMiddleware(plumberBrokenResponder(), new RecordingLogger());
            $response = null;

            $log = ErrorLog::capture(function () use ($middleware, &$response): void {
                $response = $middleware->process(Requests::make('GET', '/'), plumberFailingWith(new HttpException(404)));
            });

            $assertBare500($response);
            expect($log)->toContain('factory\nbroken');
        });
    });
});

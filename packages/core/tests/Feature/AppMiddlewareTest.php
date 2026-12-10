<?php

declare(strict_types=1);

use Plumber\App;
use Plumber\Container\Container;
use Plumber\Http\Exception\HttpException;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Http\Responder;
use Plumber\Middleware\JsonBodyParser;
use Plumber\Routing\Router;
use Plumber\Tests\Support\Fixture\CountingMiddleware;
use Plumber\Tests\Support\Fixture\NotAMiddleware;
use Plumber\Tests\Support\Fixture\Trace;
use Plumber\Tests\Support\Fixture\TraceMiddleware;
use Plumber\Tests\Support\RecordingLogger;
use Plumber\Tests\Support\Requests;
use Plumber\Tests\Support\TestApp;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

/** A closure middleware that records before/after and tags the response header X-Order with its name. */
function plumberOrderMiddleware(Trace $trace, string $name): Closure
{
    return static function (ServerRequestInterface $request, RequestHandlerInterface $handler) use ($trace, $name): ResponseInterface {
        $trace->events[] = "{$name}:before";
        $response = $handler->handle($request);
        $trace->events[] = "{$name}:after";

        return $response->withAddedHeader('X-Order', $name);
    };
}

describe('middleware order', function (): void {
    it('runs global, then group, then route middleware around the handler', function (): void {
        $trace = new Trace();
        $app = TestApp::make();
        $app->middleware(plumberOrderMiddleware($trace, 'global1'), plumberOrderMiddleware($trace, 'global2'));
        $app->group('/api', function (Router $r) use ($trace): void {
            $r->group('/v1', function (Router $r) use ($trace): void {
                $r->get('/x', static function () use ($trace): string {
                    $trace->events[] = 'handler';

                    return 'x';
                })->middleware(plumberOrderMiddleware($trace, 'route1'), plumberOrderMiddleware($trace, 'route2'));
            }, [plumberOrderMiddleware($trace, 'inner')]);
        }, [plumberOrderMiddleware($trace, 'outer')]);

        $response = $app->handle(Requests::make('GET', '/api/v1/x'));

        expect($trace->events)->toBe([
            'global1:before', 'global2:before',
            'outer:before', 'inner:before', 'route1:before', 'route2:before',
            'handler',
            'route2:after', 'route1:after', 'inner:after', 'outer:after',
            'global2:after', 'global1:after',
        ])->and($response->getHeader('X-Order'))->toBe(['route2', 'route1', 'inner', 'outer', 'global2', 'global1']);
    });

    it('appends middleware across calls and applies it to a pipeline that already ran', function (): void {
        $trace = new Trace();
        $app = TestApp::make();
        $app->get('/x', static fn() => 'x');

        $app->handle(Requests::make('GET', '/x')); // builds the pipeline
        expect($app->middleware(plumberOrderMiddleware($trace, 'a')))->toBe($app);
        $app->middleware(plumberOrderMiddleware($trace, 'b'));

        $response = $app->handle(Requests::make('GET', '/x'));

        expect($trace->events)->toBe(['a:before', 'b:before', 'b:after', 'a:after'])
            ->and($response->getStatusCode())->toBe(200);
    });

    it('does not run route middleware of other routes, nor group middleware outside the group', function (): void {
        $trace = new Trace();
        $app = TestApp::make();
        $app->get('/a', static fn() => 'a')->middleware(plumberOrderMiddleware($trace, 'only-a'));
        $app->group('/g', function (Router $r): void {
            $r->get('/b', static fn() => 'b');
        }, [plumberOrderMiddleware($trace, 'only-g')]);
        $app->get('/c', static fn() => 'c');

        $app->handle(Requests::make('GET', '/c'));

        expect($trace->events)->toBe([]);
    });

    it('runs global middleware for 404s (the exception passes through it, ErrorMiddleware is outermost), but no route middleware', function (): void {
        $trace = new Trace();
        $app = TestApp::make();
        $app->middleware(plumberOrderMiddleware($trace, 'global'));
        $app->get('/x', static fn() => 'x')->middleware(plumberOrderMiddleware($trace, 'route'));

        $response = $app->handle(Requests::make('GET', '/missing'));

        expect($response->getStatusCode())->toBe(404)
            ->and($trace->events)->toBe(['global:before']);
    });

    it('runs outer middleware around error handling, in order, before global middleware', function (): void {
        $trace = new Trace();
        $app = TestApp::make();
        $app->middleware(plumberOrderMiddleware($trace, 'global'));
        $app->outerMiddleware(plumberOrderMiddleware($trace, 'outer1'));
        $app->outerMiddleware(plumberOrderMiddleware($trace, 'outer2'));
        $app->get('/x', static fn() => 'x');

        $app->handle(Requests::make('GET', '/x'));

        expect($trace->events)->toBe([
            'outer1:before', 'outer2:before', 'global:before',
            'global:after', 'outer2:after', 'outer1:after',
        ]);
    });

    it('lets outer middleware add headers to error responses: 404, HttpException and 500', function (string $path, int $status): void {
        $app = TestApp::make();
        $app->outerMiddleware(static fn(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface
            => $next->handle($request)->withHeader('X-Outer', 'yes'));
        $app->get('/401', static fn() => throw new HttpException(401, 'Unauthorized'));
        $app->get('/500', static fn() => throw new RuntimeException('boom'));

        $response = $app->handle(Requests::make('GET', $path));

        expect($response->getStatusCode())->toBe($status)
            ->and($response->getHeaderLine('X-Outer'))->toBe('yes');
    })->with([
        'no route' => ['/missing', 404],
        'HttpException' => ['/401', 401],
        'unexpected failure' => ['/500', 500],
    ]);

    it('lets an outer middleware failure escape the app', function (): void {
        $app = TestApp::make();
        $app->outerMiddleware(static fn(): ResponseInterface => throw new RuntimeException('outer broke'));
        $app->get('/x', static fn() => 'x');

        expect(static fn() => $app->handle(Requests::make('GET', '/x')))
            ->toThrow(RuntimeException::class, 'outer broke');
    });

    it('applies outer middleware added after the pipeline already ran', function (): void {
        $app = TestApp::make();
        $app->get('/x', static fn() => 'x');
        $app->handle(Requests::make('GET', '/x'));

        $app->outerMiddleware(static fn(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface
            => $next->handle($request)->withHeader('X-Outer', 'late'));

        expect($app->handle(Requests::make('GET', '/x'))->getHeaderLine('X-Outer'))->toBe('late');
    });
});

describe('middleware kinds', function (): void {
    it('resolves class-string middleware from the container (global, group, route)', function (): void {
        $container = new Container();
        $container->instance(LoggerInterface::class, new RecordingLogger());
        $trace = new Trace();
        $container->instance(Trace::class, $trace);
        $app = new App($container);

        $app->middleware(TraceMiddleware::class);
        $app->group('/g', function (Router $r): void {
            $r->get('/x', static fn() => 'x')->middleware(TraceMiddleware::class);
        }, [TraceMiddleware::class]);

        $response = $app->handle(Requests::make('GET', '/g/x'));

        expect($trace->events)->toBe(array_merge(
            array_fill(0, 3, 'class:before'),
            array_fill(0, 3, 'class:after'),
        ))->and($response->getHeader('X-Trace'))->toBe(['class', 'class', 'class']);
    });

    it('does not resolve a class-string middleware before a request reaches it', function (): void {
        $resolved = 0;
        $container = new Container();
        $container->instance(LoggerInterface::class, new RecordingLogger());
        $container->set('lazy', static function () use (&$resolved): MiddlewareInterface {
            ++$resolved;

            return new class implements MiddlewareInterface {
                public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
                {
                    return $handler->handle($request);
                }
            };
        });
        $app = new App($container);
        $app->get('/x', static fn() => 'x')->middleware('lazy');
        $app->handle(Requests::make('GET', '/missing'));

        expect($resolved)->toBe(0);

        $app->handle(Requests::make('GET', '/x'));
        expect($resolved)->toBe(1);
    });

    it('accepts middleware instances', function (): void {
        $app = TestApp::make();
        $app->middleware(new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                return $handler->handle($request)->withHeader('X-Instance', 'yes');
            }
        });
        $app->get('/x', static fn() => 'x');

        expect($app->handle(Requests::make('GET', '/x'))->getHeaderLine('X-Instance'))->toBe('yes');
    });

    it('lets a middleware answer without reaching the handler', function (): void {
        $reached = false;
        $app = TestApp::make();
        $app->get('/secret', static function () use (&$reached): string {
            $reached = true;

            return 'x';
        })->middleware(static fn() => new HttpFactory()->createResponse(401));

        expect($app->handle(Requests::make('GET', '/secret'))->getStatusCode())->toBe(401)
            ->and($reached)->toBeFalse();
    });

    it('lets a middleware pass data to the handler through request attributes', function (): void {
        $app = TestApp::make();
        $app->middleware(static fn(ServerRequestInterface $r, RequestHandlerInterface $h) => $h->handle($r->withAttribute('user', 'ann')));
        $app->get('/me', static fn(ServerRequestInterface $request) => ['user' => $request->getAttribute('user')]);

        expect(Requests::decode($app->handle(Requests::make('GET', '/me'))))->toBe(['user' => 'ann']);
    });

    it('turns exceptions thrown by middleware into responses', function (): void {
        $app = TestApp::make();
        $app->middleware(static fn() => throw new HttpException(429, headers: ['Retry-After' => '30']));
        $app->get('/x', static fn() => 'x');

        $response = $app->handle(Requests::make('GET', '/x'));

        expect($response->getStatusCode())->toBe(429)
            ->and($response->getHeaderLine('Retry-After'))->toBe('30');
    });

    it('lets a global middleware decorate the errors it catches, and only those', function (): void {
        $app = TestApp::make();
        $app->middleware(static function (ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface {
            try {
                return $handler->handle($request)->withHeader('X-App', 'plumber');
            } catch (HttpException $e) {
                return new Responder()->json(['error' => $e->getMessage()], $e->status, [...$e->headers, 'X-App' => 'plumber']);
            }
        });
        $app->get('/ok', static fn() => 'ok');
        $app->get('/boom', static fn(): never => throw new RuntimeException('boom'));

        $missing = $app->handle(Requests::make('GET', '/missing'));
        $notAllowed = $app->handle(Requests::make('PUT', '/ok'));

        expect($app->handle(Requests::make('GET', '/ok'))->getHeaderLine('X-App'))->toBe('plumber')
            ->and($missing->getStatusCode())->toBe(404)
            ->and($missing->getHeaderLine('X-App'))->toBe('plumber')
            ->and($notAllowed->getStatusCode())->toBe(405)
            ->and($notAllowed->getHeaderLine('X-App'))->toBe('plumber')
            ->and($notAllowed->getHeaderLine('Allow'))->toBe('GET, HEAD')
            ->and($app->handle(Requests::make('GET', '/boom'))->getHeaderLine('X-App'))->toBe('');
    });

    it('shares a middleware instance, or a set() class, between requests, and builds an autowired class anew', function (): void {
        $instance = TestApp::make();
        $instance->middleware(new CountingMiddleware());
        $bound = TestApp::make();
        $bound->container->set(CountingMiddleware::class, static fn(): CountingMiddleware => new CountingMiddleware());
        $bound->middleware(CountingMiddleware::class);
        $autowired = TestApp::make();
        $autowired->middleware(CountingMiddleware::class);

        $seen = static function (App $app): array {
            $app->get('/x', static fn() => 'x');

            return [
                $app->handle(Requests::make('GET', '/x'))->getHeaderLine('X-Seen'),
                $app->handle(Requests::make('GET', '/x'))->getHeaderLine('X-Seen'),
            ];
        };

        expect($seen($instance))->toBe(['1', '2'])
            ->and($seen($bound))->toBe(['1', '2'])
            ->and($seen($autowired))->toBe(['1', '1']);
    });

    it('answers 500 for a class that is not a middleware', function (): void {
        $logger = new RecordingLogger();
        $app = TestApp::make($logger);
        $app->get('/x', static fn() => 'x')->middleware(NotAMiddleware::class);

        expect($app->handle(Requests::make('GET', '/x'))->getStatusCode())->toBe(500)
            ->and($logger->records[0]['context']['exception'])->toBeInstanceOf(LogicException::class);
    });
});

describe('JsonBodyParser end to end', function (): void {
    function plumberJsonApp(?JsonBodyParser $parser = null): App
    {
        $app = TestApp::make();
        $app->middleware($parser ?? new JsonBodyParser());
        $app->post('/echo', static fn(ServerRequestInterface $r) => ['received' => $r->getParsedBody()]);

        return $app;
    }

    it('parses a JSON body for the handler', function (): void {
        $response = plumberJsonApp()->handle(Requests::json('POST', '/echo', ['name' => 'Ann', 'tags' => ['a', 'b']]));

        expect($response->getStatusCode())->toBe(200)
            ->and(Requests::decode($response))->toBe(['received' => ['name' => 'Ann', 'tags' => ['a', 'b']]]);
    });

    it('parses +json and charset content types', function (string $type): void {
        $response = plumberJsonApp()->handle(Requests::json('POST', '/echo', ['a' => 1], $type));

        expect(Requests::decode($response))->toBe(['received' => ['a' => 1]]);
    })->with(['application/vnd.api+json', 'application/json; charset=utf-8']);

    it('leaves the parsed body empty for other content types and empty bodies', function (): void {
        $app = plumberJsonApp();

        expect(Requests::decode($app->handle(Requests::make('POST', '/echo', ['Content-Type' => 'text/plain'], '{"a":1}'))))
            ->toBe(['received' => null])
            ->and(Requests::decode($app->handle(Requests::make('POST', '/echo', ['Content-Type' => 'application/json'], ''))))
            ->toBe(['received' => null]);
    });

    it('answers 400 for malformed JSON, scalars and numbers out of range', function (string $body): void {
        $response = plumberJsonApp()->handle(Requests::make('POST', '/echo', ['Content-Type' => 'application/json'], $body));

        expect($response->getStatusCode())->toBe(400)
            ->and(Requests::decode($response))->toHaveKey('error');
    })->with(['{"a":', '"scalar"', '42', '{"n":1e999}']);

    it('answers 413 for an oversized body', function (): void {
        $response = plumberJsonApp(new JsonBodyParser(maxBytes: 16))
            ->handle(Requests::make('POST', '/echo', ['Content-Type' => 'application/json'], json_encode(['x' => str_repeat('a', 64)])));

        expect($response->getStatusCode())->toBe(413)
            ->and(Requests::decode($response))->toBe(['error' => 'The request body is too large.']);
    });

    it('answers 400 for JSON nested deeper than the limit', function (): void {
        $response = plumberJsonApp(new JsonBodyParser(maxDepth: 3))
            ->handle(Requests::make('POST', '/echo', ['Content-Type' => 'application/json'], '[[[[1]]]]'));

        expect($response->getStatusCode())->toBe(400);
    });

    it('leaves the raw body readable after parsing', function (): void {
        $app = TestApp::make();
        $app->middleware(new JsonBodyParser());
        $app->post('/raw', static fn(ServerRequestInterface $r) => ['raw' => $r->getBody()->getContents(), 'parsed' => $r->getParsedBody()]);

        $body = Requests::decode($app->handle(Requests::json('POST', '/raw', ['k' => 'v'])));

        expect($body)->toBe(['raw' => '{"k":"v"}', 'parsed' => ['k' => 'v']]);
    });

    it('can be applied to a single route', function (): void {
        $app = TestApp::make();
        $app->post('/json', static fn(ServerRequestInterface $r) => ['parsed' => $r->getParsedBody()])->middleware(new JsonBodyParser());
        $app->post('/plain', static fn(ServerRequestInterface $r) => ['parsed' => $r->getParsedBody()]);

        expect(Requests::decode($app->handle(Requests::json('POST', '/json', ['a' => 1]))))->toBe(['parsed' => ['a' => 1]])
            ->and(Requests::decode($app->handle(Requests::json('POST', '/plain', ['a' => 1]))))->toBe(['parsed' => null]);
    });
});

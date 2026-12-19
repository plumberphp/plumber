<?php

declare(strict_types=1);

use Plumber\Http\Enum\Method;
use Plumber\Http\Exception\HttpException;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Middleware\Internal\RouteHandler;
use Plumber\Middleware\Internal\RoutingMiddleware;
use Plumber\Http\Responder;
use Plumber\Routing\Internal\HandlerInvoker;
use Plumber\Routing\RouteDefinition;
use Plumber\Routing\Router;
use Plumber\Routing\ValueObject\RouteMatch;
use Plumber\Tests\Support\ArrayContainer;
use Plumber\Tests\Support\CallbackHandler;
use Plumber\Tests\Support\Requests;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

describe('RoutingMiddleware', function (): void {
    it('stores the RouteMatch as a request attribute', function (): void {
        $router = new Router();
        $route = $router->get('/users/{id}', static fn() => 'x');
        $handler = new CallbackHandler();

        new RoutingMiddleware($router)->process(Requests::make('GET', '/users/7'), $handler);

        $match = $handler->last()->getAttribute(RouteMatch::class);
        expect($match)->toBeInstanceOf(RouteMatch::class)
            ->and($match->route)->toBe($route)
            ->and($match->params)->toBe(['id' => '7']);
    });

    it('routes an empty path as "/"', function (): void {
        $router = new Router();
        $router->get('/', static fn() => 'root');
        $handler = new CallbackHandler();

        $request = Requests::make('GET', '/');
        $request = $request->withUri($request->getUri()->withPath(''));
        new RoutingMiddleware($router)->process($request, $handler);

        expect($handler->requests)->toHaveCount(1);
    });

    it('throws 404 for an unknown path', function (): void {
        $router = new Router();
        $router->get('/known', static fn() => 'x');

        expect(fn() => new RoutingMiddleware($router)->process(Requests::make('GET', '/other'), new CallbackHandler()))
            ->toThrow(fn(HttpException $e) => expect($e->status)->toBe(404)->and($e->headers)->toBe([]));
    });

    it('routes when every route is static', function (): void {
        $router = new Router();
        $router->get('/known', static fn() => 'x');
        $handler = new CallbackHandler();

        new RoutingMiddleware($router)->process(Requests::make('GET', '/known'), $handler);

        expect($handler->requests)->toHaveCount(1);

        expect(fn() => new RoutingMiddleware($router)->process(Requests::make('GET', '/other'), new CallbackHandler()))
            ->toThrow(fn(HttpException $e) => expect($e->status)->toBe(404));
    });

    it('throws 501 for a method the framework does not know', function (): void {
        expect(fn() => new RoutingMiddleware(new Router())->process(Requests::make('BREW', '/'), new CallbackHandler()))
            ->toThrow(fn(HttpException $e) => expect($e->status)->toBe(501));
    });

    it('throws 405 with an Allow header listing the allowed methods', function (array $registered, string $allow): void {
        $router = new Router();
        foreach ($registered as $method) {
            $router->map($method, '/thing', static fn() => 'x');
        }

        expect(fn() => new RoutingMiddleware($router)->process(Requests::make('DELETE', '/thing'), new CallbackHandler()))
            ->toThrow(function (HttpException $e) use ($allow): void {
                expect($e->status)->toBe(405)->and($e->headers)->toBe(['Allow' => $allow]);
            });
    })->with([
        'GET implies HEAD' => [[Method::Get], 'GET, HEAD'],
        'GET and POST' => [[Method::Get, Method::Post], 'GET, HEAD, POST'],
        'no GET, no HEAD' => [[Method::Post, Method::Put], 'POST, PUT'],
    ]);
});

describe('RouteHandler', function (): void {
    function plumberRouteHandler(): RouteHandler
    {
        $container = new ArrayContainer();

        return new RouteHandler($container, new HandlerInvoker($container, new Responder()));
    }

    it('refuses to run without a matched route', function (): void {
        expect(fn() => plumberRouteHandler()->handle(Requests::make('GET', '/')))
            ->toThrow(LogicException::class, 'No route was matched: add RoutingMiddleware before RouteHandler.');
    });

    it('runs the route middleware, then the handler', function (): void {
        $route = new RouteDefinition([Method::Get], '/x/{id}', static fn(int $id): string => "id={$id}");
        $route->middleware(static fn(ServerRequestInterface $r, $h): ResponseInterface => $h->handle($r)->withHeader('X-Route', 'mw'));
        $request = Requests::make('GET', '/x/5')->withAttribute(RouteMatch::class, new RouteMatch($route, ['id' => '5']));

        $response = plumberRouteHandler()->handle($request);

        expect((string) $response->getBody())->toBe('id=5')
            ->and($response->getHeaderLine('X-Route'))->toBe('mw');
    });

    it('lets route middleware short-circuit', function (): void {
        $called = false;
        $route = new RouteDefinition([Method::Get], '/x', static function () use (&$called): string {
            $called = true;

            return 'x';
        });
        $route->middleware(static fn() => new HttpFactory()->createResponse(403));
        $request = Requests::make('GET', '/x')->withAttribute(RouteMatch::class, new RouteMatch($route, []));

        expect(plumberRouteHandler()->handle($request)->getStatusCode())->toBe(403)
            ->and($called)->toBeFalse();
    });

    it('builds the pipeline of a route once, however many requests it serves', function (): void {
        $handler = plumberRouteHandler();
        $route = new RouteDefinition([Method::Get], '/x/{id}', static fn(int $id): string => "id={$id}");
        $route->middleware(static fn(ServerRequestInterface $r, $h): ResponseInterface => $h->handle($r));
        $pipelines = static fn(): WeakMap => new ReflectionProperty($handler, 'pipelines')->getValue($handler);

        foreach (['1', '2', '3'] as $id) {
            $request = Requests::make('GET', "/x/{$id}")
                ->withAttribute(RouteMatch::class, new RouteMatch($route, ['id' => $id]));

            expect((string) $handler->handle($request)->getBody())->toBe("id={$id}");
        }

        $first = $pipelines()[$route][1];
        $handler->handle(Requests::make('GET', '/x/4')->withAttribute(RouteMatch::class, new RouteMatch($route, ['id' => '4'])));

        expect($pipelines())->toHaveCount(1)->and($pipelines()[$route][1])->toBe($first);
    });

    it('keeps no pipeline for a route without middleware', function (): void {
        $handler = plumberRouteHandler();
        $route = new RouteDefinition([Method::Get], '/x', static fn(): string => 'x');
        $handler->handle(Requests::make('GET', '/x')->withAttribute(RouteMatch::class, new RouteMatch($route, [])));

        expect(new ReflectionProperty($handler, 'pipelines')->getValue($handler))->toHaveCount(0);
    });

    it('is freed with its pipelines, without a gc run', function (): void {
        $handler = plumberRouteHandler();
        $route = new RouteDefinition([Method::Get], '/x', static fn(): string => 'x');
        $route->middleware(static fn(ServerRequestInterface $r, $h): ResponseInterface => $h->handle($r));
        $handler->handle(Requests::make('GET', '/x')->withAttribute(RouteMatch::class, new RouteMatch($route, [])));
        $weak = WeakReference::create($handler);
        $pipelines = new ReflectionProperty($handler, 'pipelines')->getValue($handler);
        $weakPipelines = WeakReference::create($pipelines);
        unset($handler, $pipelines);

        expect($weak->get())->toBeNull()->and($weakPipelines->get())->toBeNull();
    });

    it('hands the handler the match of the request the middleware passes on', function (): void {
        $route = new RouteDefinition([Method::Get], '/x/{id}', static fn(int $id): string => "id={$id}");
        $route->middleware(
            static fn(ServerRequestInterface $r, $h): ResponseInterface => $h->handle(
                $r->withAttribute(RouteMatch::class, new RouteMatch($r->getAttribute(RouteMatch::class)->route, ['id' => '9']))
                    ->withAttribute('seen', true),
            ),
        );
        $request = Requests::make('GET', '/x/5')->withAttribute(RouteMatch::class, new RouteMatch($route, ['id' => '5']));

        expect((string) plumberRouteHandler()->handle($request)->getBody())->toBe('id=9');
    });

    it('refuses a RouteMatch swapped for another route by a middleware, and does not run its handler', function (): void {
        $other = new RouteDefinition([Method::Get], '/admin', static fn(): string => 'admin');
        $route = new RouteDefinition([Method::Get], '/x', static fn(): string => 'x');
        $route->middleware(
            static fn(ServerRequestInterface $r, $h): ResponseInterface => $h->handle(
                $r->withAttribute(RouteMatch::class, new RouteMatch($other, [])),
            ),
        );
        $request = Requests::make('GET', '/x')->withAttribute(RouteMatch::class, new RouteMatch($route, []));

        expect(fn() => plumberRouteHandler()->handle($request))
            ->toThrow(LogicException::class, 'The RouteMatch was replaced by a middleware');
    });

    it('resolves class-name middleware from the container on every request', function (): void {
        $middleware = new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                return $handler->handle($request);
            }
        };
        $container = new ArrayContainer(['mw' => $middleware]);
        $route = new RouteDefinition([Method::Get], '/x', static fn(): string => 'x');
        $route->middleware('mw');
        $handler = new RouteHandler($container, new HandlerInvoker($container, new Responder()));

        foreach ([1, 2, 3] as $_) {
            $handler->handle(Requests::make('GET', '/x')->withAttribute(RouteMatch::class, new RouteMatch($route, [])));
        }

        expect($container->gets)->toBe(3);
    });

    it('rebuilds the pipeline when the route gets more middleware', function (): void {
        $handler = plumberRouteHandler();
        $route = new RouteDefinition([Method::Get], '/x', static fn(): string => 'x');
        $route->middleware(static fn(ServerRequestInterface $r, $h): ResponseInterface => $h->handle($r));
        $request = Requests::make('GET', '/x')->withAttribute(RouteMatch::class, new RouteMatch($route, []));
        $handler->handle($request);
        $route->middleware(static fn(ServerRequestInterface $r, $h): ResponseInterface => $h->handle($r)->withHeader('X-Late', '1'));

        expect($handler->handle($request)->getHeaderLine('X-Late'))->toBe('1');
    });
});

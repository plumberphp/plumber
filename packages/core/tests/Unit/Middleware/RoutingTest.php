<?php

declare(strict_types=1);

use NandorDudas\Plumber\Http\Enum\Method;
use NandorDudas\Plumber\Http\Exception\HttpException;
use NandorDudas\Plumber\Http\Factory\HttpFactory;
use NandorDudas\Plumber\Middleware\RouteHandler;
use NandorDudas\Plumber\Middleware\RoutingMiddleware;
use NandorDudas\Plumber\Http\Responder;
use NandorDudas\Plumber\Routing\HandlerInvoker;
use NandorDudas\Plumber\Routing\Route;
use NandorDudas\Plumber\Routing\Router;
use NandorDudas\Plumber\Routing\ValueObject\RouteMatch;
use NandorDudas\Plumber\Tests\Support\ArrayContainer;
use NandorDudas\Plumber\Tests\Support\CallbackHandler;
use NandorDudas\Plumber\Tests\Support\Requests;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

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
        $route = new Route([Method::Get], '/x/{id}', static fn(int $id): string => "id={$id}");
        $route->middleware(static fn(ServerRequestInterface $r, $h): ResponseInterface => $h->handle($r)->withHeader('X-Route', 'mw'));
        $request = Requests::make('GET', '/x/5')->withAttribute(RouteMatch::class, new RouteMatch($route, ['id' => '5']));

        $response = plumberRouteHandler()->handle($request);

        expect((string) $response->getBody())->toBe('id=5')
            ->and($response->getHeaderLine('X-Route'))->toBe('mw');
    });

    it('lets route middleware short-circuit', function (): void {
        $called = false;
        $route = new Route([Method::Get], '/x', static function () use (&$called): string {
            $called = true;

            return 'x';
        });
        $route->middleware(static fn() => new HttpFactory()->createResponse(403));
        $request = Requests::make('GET', '/x')->withAttribute(RouteMatch::class, new RouteMatch($route, []));

        expect(plumberRouteHandler()->handle($request)->getStatusCode())->toBe(403)
            ->and($called)->toBeFalse();
    });
});

<?php

declare(strict_types=1);

use Mcp\Server\Exception\ToolCallException;
use NandorDudas\Plumber\Container\Exception\ContainerException;
use NandorDudas\Plumber\Container\Exception\NotFoundException;
use NandorDudas\Plumber\Mcp\AppTools;
use NandorDudas\Plumber\Mcp\Cli;
use NandorDudas\Plumber\Mcp\Tests\Fixtures\AddHeader;
use NandorDudas\Plumber\Mcp\Tests\Fixtures\Greeter;
use NandorDudas\Plumber\Mcp\Tests\Fixtures\NeedsApiKey;
use NandorDudas\Plumber\Mcp\Tests\Fixtures\UserController;

function tools(): AppTools
{
    $loaded = Cli::load(__DIR__ . '/../Fixtures/bootstrap.php') ?? throw new LogicException('The fixture app did not load.');

    return new AppTools(...$loaded);
}

describe('app_info', function (): void {
    it('reports the runtime, the app and the installed plumber packages', function (): void {
        $info = tools()->appInfo();

        expect($info['php'])->toBe(PHP_VERSION)
            ->and($info['bootstrap'])->toEndWith('Fixtures/bootstrap.php')
            ->and($info['debug'])->toBeFalse()
            ->and($info['routes'])->toBe(4)
            ->and($info['packages'])->toHaveKeys(['nandordudas/plumber-php', 'nandordudas/result-php']);
    });
});

describe('list_routes', function (): void {
    it('lists every route in registration order with its handler and middleware', function (): void {
        $routes = tools()->listRoutes();

        expect(array_column($routes, 'path'))->toBe(['/up', '/users/{id:\d+}', '/users', '/admin/users/{id:\d+}'])
            ->and($routes[0]['handler'])->toStartWith('Closure at ')->toContain('bootstrap.php:')
            ->and($routes[1])->toBe([
                'methods' => ['GET'],
                'path' => '/users/{id:\d+}',
                'name' => 'users.show',
                'handler' => UserController::class . '::show',
                'middleware' => [],
            ])
            ->and($routes[3]['middleware'])->toBe([AddHeader::class]);
    });

    it('filters by method, case-insensitively, and by text in the path', function (): void {
        expect(array_column(tools()->listRoutes(method: 'post'), 'path'))->toBe(['/users'])
            ->and(array_column(tools()->listRoutes(path: '/admin'), 'name'))->toBe(['admin.users.destroy'])
            ->and(tools()->listRoutes(method: 'GET', path: '/nothing'))->toBe([]);
    });

    it('rejects an unknown method with the valid ones', function (): void {
        expect(static fn() => tools()->listRoutes(method: 'FETCH'))
            ->toThrow(ToolCallException::class, 'Unknown method "FETCH"; use one of GET, HEAD, POST');
    });
});

describe('match_route', function (): void {
    it('gives the route and its parameters', function (): void {
        $match = tools()->matchRoute('get', '/users/42');

        expect($match['status'])->toBe(200)
            ->and($match['route']['name'] ?? null)->toBe('users.show')
            ->and($match['params'] ?? null)->toBe(['id' => '42']);
    });

    it('gives 405 with the allowed methods, and 404 for an unknown path', function (): void {
        expect(tools()->matchRoute('PUT', '/users'))->toBe(['status' => 405, 'allowed' => ['POST']])
            ->and(tools()->matchRoute('GET', '/users/abc'))->toBe(['status' => 404]);
    });
});

describe('route_url', function (): void {
    it('builds a named route with extra values as the query string', function (): void {
        expect(tools()->routeUrl('users.show', ['id' => 7, 'tab' => 'posts']))->toBe('/users/7?tab=posts');
    });

    it('reports an unknown name to the agent', function (): void {
        expect(static fn() => tools()->routeUrl('users.missing'))
            ->toThrow(ToolCallException::class, 'No route is named users.missing.');
    });
});

describe('resolve_service', function (): void {
    it('gives the type a binding resolves to', function (): void {
        expect(tools()->resolveService(Greeter::class))->toBe([
            'id' => Greeter::class,
            'has' => true,
            'type' => 'NandorDudas\Plumber\Mcp\Tests\Fixtures\PoliteGreeter',
        ]);
    });

    it('explains why a class cannot be autowired', function (): void {
        $result = tools()->resolveService(NeedsApiKey::class);

        expect($result['has'])->toBeTrue()
            ->and($result['error'] ?? null)->toBe(ContainerException::class)
            ->and($result['message'] ?? '')->toContain('parameter $apiKey (string) is not a class and has no default value');
    });

    it('reports an unknown id', function (): void {
        $result = tools()->resolveService('Missing\Thing');

        expect($result['has'])->toBeFalse()->and($result['error'] ?? null)->toBe(NotFoundException::class);
    });
});

describe('send_request', function (): void {
    it('runs a request through routing, the controller and the container', function (): void {
        expect(tools()->sendRequest('GET', '/users/7'))->toMatchArray([
            'status' => 200,
            'body' => '{"id":7,"greeting":"Hello, user 7."}',
            'truncated' => false,
        ]);
    });

    it('sends headers and a body through the global middleware', function (): void {
        $response = tools()->sendRequest('POST', '/users', ['content-type' => 'application/json'], '{"name":"Ada"}');

        expect($response['status'])->toBe(200)
            ->and($response['headers']['Content-Type'] ?? null)->toBe('application/json')
            ->and($response['body'])->toBe('{"name":"Ada"}');
    });

    it('applies group middleware and answers errors as the app does', function (): void {
        expect(tools()->sendRequest('DELETE', '/admin/users/3')['headers']['x-admin'] ?? null)->toBe('yes')
            ->and(tools()->sendRequest('GET', '/nowhere')['status'])->toBe(404)
            ->and(tools()->sendRequest('PUT', '/users')['headers']['Allow'] ?? null)->toBe('POST');
    });

    it('cuts a long body and says so', function (): void {
        $loaded = Cli::load(__DIR__ . '/../Fixtures/bootstrap.php') ?? throw new LogicException();
        $loaded[0]->get('/big', static fn(): string => str_repeat('x', AppTools::MAX_BODY + 1));
        $response = new AppTools(...$loaded)->sendRequest('GET', '/big');

        expect(strlen($response['body']))->toBe(AppTools::MAX_BODY)->and($response['truncated'])->toBeTrue();
    });
});

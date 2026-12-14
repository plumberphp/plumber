<?php

declare(strict_types=1);

namespace Bench;

/**
 * What each scenario sends and what every framework must answer, so a row never times a 500 under a 200 label.
 * `body` null means a GET. `json` null means only the status is checked.
 */
final class Scenarios
{
    /** @return array<string, array{method: string, uri: string, body: ?string, status: int, json: ?array<array-key, mixed>, httpOnly?: bool}> */
    public static function all(): array
    {
        return [
        // No routes registered at all: the floor, a 404.
        'empty' => ['method' => 'GET', 'uri' => '/hello', 'body' => null, 'status' => 404, 'json' => null],
        // One closure route.
        'hello' => [
            'method' => 'GET',
            'uri' => '/hello',
            'body' => null,
            'status' => 200,
            'json' => ['message' => 'Hello, world!'],
        ],
        // One closure route with an int parameter.
        'param' => ['method' => 'GET', 'uri' => '/users/42', 'body' => null, 'status' => 200, 'json' => ['id' => 42]],
        // 20 and 200 static routes, the request hits the last one registered.
        'routes20' => [
            'method' => 'GET',
            'uri' => '/static/19',
            'body' => null,
            'status' => 200,
            'json' => ['i' => 19],
        ],
        'routes200' => [
            'method' => 'GET',
            'uri' => '/static/199',
            'body' => null,
            'status' => 200,
            'json' => ['i' => 199],
        ],
        // 20 routes registered, the request matches none.
        'miss20' => ['method' => 'GET', 'uri' => '/nope', 'body' => null, 'status' => 404, 'json' => null],
        // A controller class with a service injected by the container.
        'controller' => [
            'method' => 'GET',
            'uri' => '/users/42',
            'body' => null,
            'status' => 200,
            'json' => ['id' => 42, 'greeting' => 'Hello, user 42!'],
        ],
        // Three middleware around the closure route.
        'middleware' => [
            'method' => 'GET',
            'uri' => '/hello',
            'body' => null,
            'status' => 200,
            'json' => ['message' => 'Hello, world!'],
        ],
        // Hostile requests (security.php): the JSON echo, a handler that fails with a secret in its message, a
        // DELETE-only route. The spec is the readiness probe.
        'security' => [
            'method' => 'GET',
            'uri' => '/hello',
            'body' => null,
            'status' => 200,
            'json' => ['message' => 'Hello, world!'],
            'httpOnly' => true,
        ],
        // A JSON request body parsed and echoed.
        'json' => [
            'method' => 'POST',
            'uri' => '/echo',
            'body' => '{"name":"ada","n":1}',
            'status' => 200,
            'json' => ['name' => 'ada', 'n' => 1],
        ],
        // A response of n items (a list endpoint): small and large JSON out.
        'list' => ['method' => 'GET', 'uri' => '/items/10', 'body' => null, 'status' => 200, 'json' => ['items' => Items::make(10)]],
        // A handler that waits 5 ms, as if on a database: a long request. Only over HTTP, where waiting is real.
        'slow' => ['method' => 'GET', 'uri' => '/slow', 'body' => null, 'status' => 200, 'json' => ['message' => 'Hello, world!'], 'httpOnly' => true],
        // Everything at once: 3 middleware, JSON body, controller, injected service.
        'full' => [
            'method' => 'POST',
            'uri' => '/users',
            'body' => '{"name":"ada"}',
            'status' => 200,
            'json' => ['id' => 1, 'name' => 'ada', 'greeting' => 'Hello, ada!'],
        ],
        ];
    }

    public static function middleware(string $scenario): bool
    {
        return in_array($scenario, ['middleware', 'full'], true);
    }

    public static function jsonBody(string $scenario): bool
    {
        return in_array($scenario, ['json', 'full', 'security'], true);
    }
}

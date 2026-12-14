<?php

declare(strict_types=1);

use Plumber\Mcp\Tests\Fixtures\Greeter;
use Plumber\Mcp\Tests\Fixtures\PoliteGreeter;

/**
 * Starts bin/plumber-mcp on the fixture app and talks JSON-RPC to it over STDIO, as an MCP client does.
 *
 * @param list<array<string, mixed>> $messages
 *
 * @return array<int, array<string, mixed>> responses by request id
 */
function mcpConverse(array $messages): array
{
    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/../../bin/plumber-mcp', __DIR__ . '/../Fixtures/bootstrap.php'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    if (!is_resource($process)) {
        throw new LogicException('plumber-mcp did not start.');
    }

    foreach ($messages as $message) {
        fwrite($pipes[0], json_encode($message, JSON_THROW_ON_ERROR) . "\n");
    }
    fclose($pipes[0]);

    $responses = [];
    while (($line = fgets($pipes[1])) !== false) {
        /** @var array<string, mixed> $response */
        $response = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        if (isset($response['id']) && is_int($response['id'])) {
            $responses[$response['id']] = $response;
        }
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    return $responses;
}

/**
 * @param array<string, mixed> $arguments
 *
 * @return array<string, mixed>
 */
function mcpCall(int $id, string $tool, array $arguments = []): array
{
    return ['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $arguments]];
}

it('serves the app over MCP on STDIO', function (): void {
    $responses = mcpConverse([
        ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-06-18',
            'capabilities' => (object) [],
            'clientInfo' => ['name' => 'test', 'version' => '1.0'],
        ]],
        ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
        ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
        mcpCall(3, 'match_route', ['method' => 'GET', 'path' => '/users/42']),
        mcpCall(4, 'send_request', ['method' => 'POST', 'uri' => '/users', 'headers' => ['content-type' => 'application/json'], 'body' => '{"a":1}']),
        mcpCall(5, 'route_url', ['name' => 'nope']),
        mcpCall(6, 'app_info'),
        mcpCall(7, 'list_routes', ['method' => 'POST']),
        mcpCall(8, 'resolve_service', ['id' => Greeter::class]),
        // a placeholder value that is neither a string nor an int is refused before the router sees it
        mcpCall(9, 'route_url', ['name' => 'users.show', 'params' => ['id' => ['x']]]),
        mcpCall(10, 'route_url', ['name' => 'users.show', 'params' => ['id' => 7, 'tab' => 'posts']]),
    ]);

    expect($responses[1]['result']['serverInfo']['name'] ?? null)->toBe('plumber-php')
        ->and($responses[1]['result']['instructions'] ?? '')->toContain('send_request runs the real app')
        ->and($responses[1]['result']['instructions'] ?? '')->toContain("route_url for a named route's URL");

    $tools = array_column($responses[2]['result']['tools'] ?? [], null, 'name');
    expect(array_keys($tools))->toEqualCanonicalizing(['app_info', 'list_routes', 'match_route', 'route_url', 'resolve_service', 'send_request'])
        ->and(array_map(static fn(array $tool): mixed => $tool['annotations'] ?? null, $tools))->toEqual([
            'app_info' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            'list_routes' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            'match_route' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            'route_url' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            // runs the binding's factory: a client must not take it for read-only
            'resolve_service' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false],
            'send_request' => ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => true],
        ])
        ->and($tools['send_request']['inputSchema']['required'] ?? [])->toBe(['method', 'uri'])
        ->and($tools['send_request']['inputSchema']['properties']['headers']['type'] ?? null)->toBe('object')
        ->and($tools['resolve_service']['inputSchema']['required'] ?? [])->toBe(['id'])
        ->and($tools['list_routes']['inputSchema']['required'] ?? [])->toBe([]);

    $match = json_decode($responses[3]['result']['content'][0]['text'] ?? '', true);
    expect($match['route']['name'] ?? null)->toBe('users.show')->and($match['params'] ?? null)->toBe(['id' => '42']);

    $sent = json_decode($responses[4]['result']['content'][0]['text'] ?? '', true);
    expect($sent['status'] ?? null)->toBe(200)->and($sent['body'] ?? null)->toBe('{"a":1}');

    expect($responses[5]['result']['isError'] ?? null)->toBeTrue()
        ->and($responses[5]['result']['content'][0]['text'] ?? '')->toBe('No route is named nope.');

    $info = json_decode($responses[6]['result']['content'][0]['text'] ?? '', true);
    expect($info['routes'] ?? null)->toBe(4)->and($info['bootstrap'] ?? '')->toEndWith('Fixtures/bootstrap.php');

    $routes = json_decode($responses[7]['result']['content'][0]['text'] ?? '', true);
    expect(array_column($routes ?? [], 'path'))->toBe(['/users']);

    $service = json_decode($responses[8]['result']['content'][0]['text'] ?? '', true);
    expect($service['type'] ?? null)->toBe(PoliteGreeter::class);

    expect($responses[9]['error']['code'] ?? null)->toBe(-32_602)
        ->and($responses[10]['result']['content'][0]['text'] ?? '')->toBe('/users/7?tab=posts');
});

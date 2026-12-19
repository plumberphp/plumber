<?php

declare(strict_types=1);

use Plumber\Mcp\Tests\Fixtures\Greeter;
use Plumber\Mcp\Tests\Fixtures\PoliteGreeter;

/**
 * Starts bin/plumber-mcp on $bootstrap, sends $messages on STDIN as an MCP client does, and waits for it to exit.
 *
 * @param list<array<string, mixed>> $messages
 *
 * @return array{status: int, stdout: string, stderr: string}
 */
function mcpRunServer(string $bootstrap, array $messages): array
{
    $stderr = tmpfile() ?: throw new LogicException('No temporary file for STDERR.');
    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/../../bin/plumber-mcp', $bootstrap],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $stderr],
        $pipes,
    );
    if (!is_resource($process)) {
        throw new LogicException('plumber-mcp did not start.');
    }

    foreach ($messages as $message) {
        fwrite($pipes[0], json_encode($message, JSON_THROW_ON_ERROR) . "\n");
    }
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($process);
    rewind($stderr);

    return ['status' => $status, 'stdout' => $stdout, 'stderr' => (string) stream_get_contents($stderr)];
}

/**
 * Talks JSON-RPC to bin/plumber-mcp over STDIO, on the fixture app unless another bootstrap is given.
 *
 * @param list<array<string, mixed>> $messages
 *
 * @return array<int, array<string, mixed>> responses by request id
 */
function mcpConverse(array $messages, string $bootstrap = __DIR__ . '/../Fixtures/bootstrap.php'): array
{
    $responses = [];
    foreach (explode("\n", trim(mcpRunServer($bootstrap, $messages)['stdout'])) as $line) {
        /** @var array<string, mixed> $response */
        $response = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        if (isset($response['id']) && is_int($response['id'])) {
            $responses[$response['id']] = $response;
        }
    }

    return $responses;
}

/**
 * Runs $check with a bootstrap.php made of $source, and deletes the file afterwards.
 *
 * @template T
 *
 * @param Closure(string): T $check given the file's path
 *
 * @return T
 */
function mcpWithBootstrap(string $source, Closure $check): mixed
{
    $file = tempnam(sys_get_temp_dir(), 'plumber-mcp-bootstrap') ?: throw new LogicException('No temporary file.');
    file_put_contents($file, $source);

    try {
        return $check($file);
    } finally {
        unlink($file);
    }
}

/**
 * The handshake every conversation starts with.
 *
 * @return list<array<string, mixed>>
 */
function mcpHandshake(): array
{
    return [
        ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-06-18',
            'capabilities' => (object) [],
            'clientInfo' => ['name' => 'test', 'version' => '1.0'],
        ]],
        ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
    ];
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
        mcpCall(11, 'resolve_service', ['id' => 'broken.db']),
    ]);

    expect($responses[1]['result']['serverInfo']['name'] ?? null)->toBe('plumber-php')
        ->and($responses[1]['result']['instructions'] ?? '')->toContain('send_request runs the real app')
        ->and($responses[1]['result']['instructions'] ?? '')->toContain("route_url for a named route's URL")
        // an agent without the skill must not take the mask for the app's output
        ->and($responses[1]['result']['instructions'] ?? '')->toContain('come back as ***');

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

    // What goes over the wire, structured content and text alike, carries the masked message only.
    $broken = json_decode($responses[11]['result']['content'][0]['text'] ?? '', true);
    expect($broken['message'] ?? null)->toBe('No database at mysql://***@db/x')
        ->and(json_encode($responses[11], JSON_THROW_ON_ERROR))->not->toContain('hunter2');
});

// A debug app's 500 body carries the trace into the agent's context, and a trace lists the calls' arguments: a
// password passed as one has no shape a mask could recognise, so the server keeps argument values out of traces.
it('keeps argument values out of the trace a debug app answers with', function (): void {
    $bootstrap = <<<'PHP'
        <?php
        function mcpServerTestConnect(string $host, string $user, string $password): never
        {
            throw new RuntimeException("No database at {$host}.");
        }

        $app = new Plumber\App(new Plumber\Container\Container(), debug: true);
        $app->get('/orders', static fn(): never => mcpServerTestConnect('db', 'app', 'hunter2'));

        return $app;
        PHP;

    $responses = mcpWithBootstrap($bootstrap, static fn(string $file): array => mcpConverse(
        [...mcpHandshake(), mcpCall(2, 'send_request', ['method' => 'GET', 'uri' => '/orders'])],
        $file,
    ));
    $sent = json_decode($responses[2]['result']['content'][0]['text'] ?? '', true);
    $error = json_decode($sent['body'] ?? '', true);

    expect($sent['status'] ?? null)->toBe(500)
        ->and($error['exception']['message'] ?? null)->toBe('No database at db.')
        ->and(implode("\n", $error['exception']['trace'] ?? []))->toContain('mcpServerTestConnect()')
        ->and(json_encode($responses[2], JSON_THROW_ON_ERROR))->not->toContain('hunter2');
});

// Uncaught, PHP reports an exception where display_errors points, which on the command line is STDOUT: the client
// would read the report, a DSN and all, as protocol messages.
it('reports a bootstrap that throws on STDERR, never on STDOUT, which carries the protocol', function (): void {
    $run = mcpWithBootstrap(
        "<?php\nthrow new RuntimeException('No database at the configured host.');\n",
        static fn(string $file): array => mcpRunServer($file, mcpHandshake()),
    );

    expect($run['stdout'])->toBe('')
        ->and($run['stderr'])->toContain('Uncaught RuntimeException: No database at the configured host.')
        ->and($run['status'])->toBe(255);
});

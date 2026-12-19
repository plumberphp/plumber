<?php

declare(strict_types=1);

use Mcp\Server\Exception\ToolCallException;
use Plumber\Mcp\Internal\AppTools;
use Plumber\Mcp\Internal\Cli;

// The samples of docs/index.md, run as printed: the page's `bootstrap.php` is loaded from the page itself, and each
// request/answer pair of its JSON blocks is replayed against it. Change a sample there and this fails until the page
// and the real answer agree.

/**
 * The fenced blocks of one language on the docs page, in order.
 *
 * @return list<string>
 */
function mcpDocsBlocks(string $language): array
{
    $page = file_get_contents(__DIR__ . '/../../docs/index.md') ?: throw new LogicException('docs/index.md is unreadable.');
    preg_match_all('/^```' . $language . '\n(.*?)^```$/ms', $page, $matches);

    return $matches[1];
}

/**
 * The page's app, loaded once: its `Counter` and `Mailer` are global classes, which a process can declare only once.
 *
 * @return array{AppTools, string} the tools, and the path the page's file was loaded from
 */
function mcpDocsApp(): array
{
    static $loaded = null;
    if ($loaded === null) {
        $file = tempnam(sys_get_temp_dir(), 'plumber-mcp-docs');
        file_put_contents($file, mcpDocsBlocks('php')[0] ?? throw new LogicException('The page lost its PHP sample.'));
        $app = Cli::load($file) ?? throw new LogicException('The documented bootstrap.php did not load.');
        unlink($file);
        $loaded = [new AppTools(...$app), $app[1]];
    }

    return $loaded;
}

/**
 * The JSON blocks of the page that are request/answer pairs: everything but the `mcpServers` settings.
 *
 * @return list<list<string>> [request, answer] pairs; the last has no answer, the page describes it in prose
 */
function mcpDocsExchanges(): array
{
    $blocks = array_filter(mcpDocsBlocks('json'), static fn(string $block): bool => !str_contains($block, 'mcpServers'));

    return array_chunk(array_values($blocks), 2);
}

describe('the documented tool calls', function (): void {
    $tools = ['match_route'];
    $methods = [
        'list_routes' => 'listRoutes',
        'match_route' => 'matchRoute',
        'route_url' => 'routeUrl',
        'resolve_service' => 'resolveService',
        'send_request' => 'sendRequest',
    ];

    it('covers every request and answer the page shows, then the one request it describes in prose', function () use ($tools): void {
        $exchanges = array_map('count', mcpDocsExchanges());

        expect($exchanges)->toBe([...array_fill(0, count($tools), 2), 1]);
    });

    foreach ($tools as $i => $tool) {
        it("answers call #{$i} ({$tool}) as the page prints it", function () use ($i, $tool, $methods): void {
            [$app, $path] = mcpDocsApp();
            [$request, $answer] = mcpDocsExchanges()[$i];

            $actual = $app->{$methods[$tool]}(...json_decode($request, associative: true, flags: JSON_THROW_ON_ERROR));
            // The page shows the app at /app/bootstrap.php; the test loads it from a temporary file.
            $actual = json_decode(
                str_replace($path, '/app/bootstrap.php', json_encode($actual, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
                associative: true,
                flags: JSON_THROW_ON_ERROR,
            );

            expect($actual)->toEqual(json_decode($answer, associative: true, flags: JSON_THROW_ON_ERROR));
        });
    }
});

describe('the documented prose', function (): void {
    it('answers the 405, the route URL and the service the page describes in a sentence', function (): void {
        [$tools] = mcpDocsApp();

        expect($tools->matchRoute('DELETE', '/users/42'))->toEqual(['status' => 405, 'allowed' => ['GET', 'HEAD']])
            ->and($tools->routeUrl('users.show', ['id' => 42, 'fields' => 'name']))->toBe('/users/42?fields=name')
            ->and($tools->resolveService('Counter'))->toEqual(['id' => 'Counter', 'has' => true, 'type' => 'Counter']);
    });

    it('refuses an unknown route name and a missing placeholder value instead of returning a URL', function (): void {
        [$tools] = mcpDocsApp();

        expect(static fn() => $tools->routeUrl('nope'))->toThrow(ToolCallException::class, 'No route is named nope.')
            ->and(static fn() => $tools->routeUrl('users.show'))->toThrow(ToolCallException::class, 'Missing route parameter id.');
    });

    it('sees no input in a JSON body sent without its content-type, and still answers 200', function (): void {
        [$tools] = mcpDocsApp();
        $response = $tools->sendRequest('POST', '/users', body: '{"name":"Ada"}');

        expect($response['status'])->toBe(200)
            ->and($response['body'])->toBe('[]');
    });

    it('keeps a service value between two requests, as a worker does', function (): void {
        [$tools] = mcpDocsApp();
        $request = json_decode(array_last(mcpDocsExchanges())[0], associative: true, flags: JSON_THROW_ON_ERROR);

        expect($request)->toBe(['method' => 'GET', 'uri' => '/hits'])
            ->and($tools->sendRequest(...$request)['body'])->toBe('{"hits":1}')
            ->and($tools->sendRequest(...$request)['body'])->toBe('{"hits":2}');
    });
});

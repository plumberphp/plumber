<?php

declare(strict_types=1);

namespace Plumber\Mcp\Internal;

use Composer\InstalledVersions;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Server;
use Plumber\App;

/**
 * The MCP server: AppTools' methods as tools, with instructions that tell the agent what the answers are.
 *
 * @internal used by Cli: mcp/sdk is 0.x, so its Server type stays out of the package's promise
 */
final class McpServer
{
    public const string INSTRUCTIONS = <<<'TEXT'
        Tools for the Plumber PHP app loaded from the project's bootstrap.php. Answers come from the running
        app (its router and container), not from reading source, so they are what a request would see.
        Use list_routes before adding or changing a route, match_route to see which handler a request
        reaches, route_url for a named route's URL, resolve_service when the container can't build a
        class, and send_request to try an endpoint. send_request runs the real app: writes are real.
        Credentials in an exception's text (a container error, a 5xx body) come back as ***.
        The app is loaded once: restart the MCP server after changing bootstrap.php or a route.
        TEXT;

    public static function build(App $app, string $bootstrap): Server
    {
        $tools = new AppTools($app, $bootstrap);
        $readOnly = new ToolAnnotations(
            readOnlyHint: true,
            destructiveHint: false,
            idempotentHint: true,
            openWorldHint: false,
        );

        return Server::builder()
            ->setServerInfo(
                'plumber-php',
                InstalledVersions::getPrettyVersion('plumberphp/mcp') ?? 'dev',
                'Routes, container and requests of a Plumber PHP app',
                websiteUrl: 'https://plumberphp.dev/guide/ai-agents',
            )
            ->setInstructions(self::INSTRUCTIONS)
            ->addTool(
                $tools->appInfo(...),
                'app_info',
                description: 'PHP version, bootstrap path, debug flag, route count and installed plumber package versions.',
                annotations: $readOnly,
            )
            ->addTool(
                $tools->listRoutes(...),
                'list_routes',
                description: 'Every registered route in matching order (the first match wins): methods, path pattern, name, handler and route middleware. Filter by method or by text in the path.',
                annotations: $readOnly,
            )
            ->addTool(
                $tools->matchRoute(...),
                'match_route',
                description: 'Which route a request reaches and its path parameters, or 404, or 405 with the allowed methods.',
                annotations: $readOnly,
            )
            ->addTool(
                $tools->routeUrl(...),
                'route_url',
                description: 'The URL of a named route with the given placeholder values; extra values become the query string.',
                annotations: $readOnly,
            )
            ->addTool(
                $tools->resolveService(...),
                'resolve_service',
                description: 'Builds a service from the container as the app would: the resolved type, or the container error explaining why it can\'t be built. Runs the binding\'s factory.',
                annotations: new ToolAnnotations(
                    readOnlyHint: false,
                    destructiveHint: false,
                    idempotentHint: false,
                    openWorldHint: false,
                ),
            )
            ->addTool(
                $tools->sendRequest(...),
                'send_request',
                description: 'Sends one HTTP request through the app in-process (middleware, routing, error handling) and returns status, headers and body (base64 when it is not text). Side effects are real.',
                annotations: new ToolAnnotations(
                    readOnlyHint: false,
                    destructiveHint: true,
                    idempotentHint: false,
                    openWorldHint: true,
                ),
            )
            ->build();
    }
}

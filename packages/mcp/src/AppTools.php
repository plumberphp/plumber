<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Mcp;

use Closure;
use Composer\InstalledVersions;
use Mcp\Server\Exception\ToolCallException;
use NandorDudas\Plumber\App;
use NandorDudas\Plumber\Http\Enum\Method;
use NandorDudas\Plumber\Http\Factory\HttpFactory;
use NandorDudas\Plumber\Routing\Error\MethodNotAllowed;
use NandorDudas\Plumber\Routing\Route;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * What a coding agent can ask the running app: its routes, which route a request reaches, a named route's URL,
 * how the container resolves a service, and the response to a request. Only public plumber-php API is used, so the
 * answers are the app's own, not a reading of its source.
 *
 * @phpstan-import-type RouteInfo from Describe
 */
final readonly class AppTools
{
    /** Longest response body send_request returns, in bytes. */
    public const int MAX_BODY = 65_536;

    /** The packages app_info reports, when installed. */
    private const array PACKAGES = [
        'nandordudas/plumber-php',
        'nandordudas/plumber-database',
        'nandordudas/plumber-frankenphp',
        'nandordudas/plumber-mcp',
        'nandordudas/result-php',
    ];

    public function __construct(
        private App $app,
        private string $bootstrap,
    ) {}

    /**
     * @return array{php: string, bootstrap: string, debug: bool, routes: int, packages: array<string, string>}
     */
    public function appInfo(): array
    {
        $packages = [];
        foreach (self::PACKAGES as $package) {
            if (!InstalledVersions::isInstalled($package)) {
                continue;
            }

            $packages[$package] = InstalledVersions::getPrettyVersion($package) ?? 'unknown';
        }

        return [
            'php' => PHP_VERSION,
            'bootstrap' => $this->bootstrap,
            'debug' => $this->app->debug,
            'routes' => count($this->app->router->routes),
            'packages' => $packages,
        ];
    }

    /**
     * @param ?string $method only routes answering this HTTP method, e.g. GET
     * @param ?string $path only routes whose pattern contains this text, e.g. /users
     *
     * @return list<RouteInfo>
     */
    public function listRoutes(?string $method = null, ?string $path = null): array
    {
        $only = $method === null ? null : self::method($method);

        return array_values(array_map(
            Describe::route(...),
            array_filter(
                $this->app->router->routes,
                static fn(Route $route): bool => (
                    ($only === null || $route->allows($only))
                    && ($path === null || str_contains($route->path, $path))
                ),
            ),
        ));
    }

    /**
     * @param string $method the request's HTTP method, e.g. GET
     * @param string $path the request path without the query string, e.g. /users/42
     *
     * @return array{status: int, route?: RouteInfo, params?: array<string, string>, allowed?: list<string>}
     */
    public function matchRoute(string $method, string $path): array
    {
        $result = $this->app->router->match(self::method($method), $path);
        if ($result->isOk()) {
            return [
                'status' => 200,
                'route' => Describe::route($result->value->route),
                'params' => $result->value->params,
            ];
        }

        $error = $result->error;
        if (!$error instanceof MethodNotAllowed) {
            return ['status' => 404];
        }

        return [
            'status' => 405,
            'allowed' => array_map(static fn(Method $allowed): string => $allowed->value, $error->allowed),
        ];
    }

    /**
     * @param string $name the route's name, e.g. users.show
     * @param array<string, string|int> $params placeholder values; keys the path doesn't use become the query string
     */
    public function routeUrl(string $name, array $params = []): string
    {
        try {
            return $this->app->router->url($name, $params);
        } catch (Throwable $e) {
            throw new ToolCallException($e->getMessage(), previous: $e);
        }
    }

    /**
     * Builds the service as the app would (a set() factory runs once and is kept), so a misconfigured binding or an
     * unresolvable constructor parameter shows the container's own error.
     *
     * @param string $id the id to resolve: an interface, a class name or a string id
     *
     * @return array{id: string, has: bool, type?: string, error?: string, message?: string}
     */
    public function resolveService(string $id): array
    {
        $container = $this->app->container;
        $has = $container->has($id);

        try {
            // @mago-expect analysis:mixed-assignment
            $value = self::quietly(static fn(): mixed => $container->get($id));

            return ['id' => $id, 'has' => $has, 'type' => get_debug_type($value)];
        } catch (Throwable $e) {
            return ['id' => $id, 'has' => $has, 'error' => $e::class, 'message' => $e->getMessage()];
        }
    }

    /**
     * Runs one request through the app in this process, with its middleware, error handling and side effects (a
     * POST that writes to the database writes to it).
     *
     * @param string $method the HTTP method, e.g. POST
     * @param string $uri the path with an optional query string, e.g. /users?after=50
     * @param array<string, string> $headers request headers, e.g. {"content-type": "application/json"}
     * @param string $body the raw request body
     *
     * @return array{status: int, headers: array<string, string>, body: string, truncated: bool}
     */
    public function sendRequest(string $method, string $uri, array $headers = [], string $body = ''): array
    {
        $factory = new HttpFactory();
        $request = $factory->createServerRequest(strtoupper($method), $uri);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        $request = $request->withBody($factory->createStream($body));
        $response = self::quietly(fn(): ResponseInterface => $this->app->handle($request));
        $content = (string) $response->getBody();

        $responseHeaders = [];
        foreach ($response->getHeaders() as $name => $values) {
            $responseHeaders[(string) $name] = implode(', ', $values);
        }

        return [
            'status' => $response->getStatusCode(),
            'headers' => $responseHeaders,
            'body' => substr($content, offset: 0, length: self::MAX_BODY),
            'truncated' => strlen($content) > self::MAX_BODY,
        ];
    }

    private static function method(string $method): Method
    {
        return (
            Method::tryFrom(strtoupper($method)) ?? throw new ToolCallException(sprintf(
                'Unknown method "%s"; use one of %s.',
                $method,
                implode(', ', array_map(static fn(Method $case): string => $case->value, Method::cases())),
            ))
        );
    }

    /**
     * Anything the app prints would corrupt the JSON-RPC stream on STDOUT, so it is dropped.
     *
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     */
    private static function quietly(Closure $work): mixed
    {
        ob_start();
        try {
            return $work();
        } finally {
            ob_end_clean();
        }
    }
}

<?php

declare(strict_types=1);

namespace Plumber\Mcp;

use Closure;
use Composer\InstalledVersions;
use InvalidArgumentException;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Exception\ToolCallException;
use Plumber\App;
use Plumber\Http\Enum\Method;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Mcp\Internal\Describe;
use Plumber\Mcp\Internal\JsonText;
use Plumber\Routing\Error\MethodNotAllowed;
use Plumber\Routing\Route;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * What a coding agent can ask the running app: its routes, which route a request reaches, a named route's URL,
 * how the container resolves a service, and the response to a request. Only public Plumber PHP API is used, so the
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
        'plumberphp/core',
        'plumberphp/database',
        'plumberphp/events',
        'plumberphp/frankenphp',
        'plumberphp/mcp',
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
     * @param string $path the request path, starting with "/", without a query string or fragment, e.g. /users/42
     *
     * @return array{status: int, route?: RouteInfo, params?: array<string, string>, allowed?: list<string>}
     */
    public function matchRoute(string $method, string $path): array
    {
        $path = $path === '' ? '/' : $path;
        if (preg_match('#^/[^?\#]*$#D', $path) !== 1) {
            throw new ToolCallException(sprintf(
                'match_route takes the path only, starting with "/" (e.g. "/users/42"), got "%s"; send_request takes a query string.',
                $path,
            ));
        }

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
    public function routeUrl(
        string $name,
        #[Schema(additionalProperties: ['type' => ['string', 'integer']])]
        array $params = [],
    ): string {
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
     * POST that writes to the database writes to it). The handler sees what a real request carries: the query
     * string, the Cookie header as cookies and, for an urlencoded POST, the form fields.
     *
     * The body is the first MAX_BODY bytes, cut between characters. When that is not UTF-8 text (an image, a gzip)
     * it is base64 and `encoding` says so. A header value that is not UTF-8 has its non-ASCII bytes written as
     * octal escapes (`caf\351`), so the response is still JSON.
     *
     * @param string $method the HTTP method, e.g. POST
     * @param string $uri the path with an optional query string, e.g. /users?after=50
     * @param array<string, string> $headers request headers, e.g. {"content-type": "application/json"}
     * @param string $body the raw request body
     *
     * @return array{
     *     status: int,
     *     headers: array<string, list<string>>,
     *     body: string,
     *     encoding: 'utf-8'|'base64',
     *     truncated: bool,
     * }
     */
    public function sendRequest(string $method, string $uri, array $headers = [], string $body = ''): array
    {
        $request = self::request(strtoupper($method), $uri, $headers, $body);
        try {
            $response = self::quietly(fn(): ResponseInterface => $this->app->handle($request));
        } catch (Throwable $e) {
            // handle() throws only when the pipeline can't be built (a Responder or logger binding that fails): say why.
            throw new ToolCallException($e::class . ': ' . $e->getMessage(), previous: $e);
        }

        $content = (string) $response->getBody();

        $responseHeaders = [];
        foreach ($response->getHeaders() as $name => $values) {
            $responseHeaders[(string) $name] = array_map(JsonText::header(...), array_values($values));
        }

        return [
            'status' => $response->getStatusCode(),
            'headers' => $responseHeaders,
            ...JsonText::body($content, self::MAX_BODY),
            'truncated' => strlen($content) > self::MAX_BODY,
        ];
    }

    /**
     * @param array<array-key, string> $headers a JSON object's numeric keys are ints
     */
    private static function request(string $method, string $uri, array $headers, string $body): ServerRequestInterface
    {
        $factory = new HttpFactory();
        try {
            $request = $factory->createServerRequest($method, $uri);
            foreach ($headers as $name => $value) {
                $request = $request->withHeader((string) $name, $value);
            }
        } catch (InvalidArgumentException $e) {
            throw new ToolCallException($e->getMessage(), previous: $e);
        }

        $query = [];
        parse_str($request->getUri()->getQuery(), $query);
        $request = $request
            ->withQueryParams($query)
            ->withCookieParams(self::cookies($request->getHeaderLine('Cookie')))
            ->withBody($factory->createStream($body));

        $isForm = preg_match('#^application/x-www-form-urlencoded\b#i', $request->getHeaderLine('Content-Type')) === 1;
        if ($method === 'POST' && $isForm) {
            $form = [];
            parse_str($body, $form);
            $request = $request->withParsedBody($form);
        }

        return $request;
    }

    /**
     * What PHP puts in $_COOKIE for the common cases: the first value of a name wins, values are percent-decoded.
     *
     * @return array<string, string>
     */
    private static function cookies(string $header): array
    {
        $cookies = [];
        foreach (explode(';', $header) as $pair) {
            [$name, $value] = [...explode('=', $pair, limit: 2), ''];
            $name = trim($name);
            if ($name !== '') {
                $cookies[$name] ??= rawurldecode(trim($value));
            }
        }

        return $cookies;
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
     * Anything the app prints would corrupt the JSON-RPC stream on STDOUT, so it is dropped, along with any output
     * buffer the app opened and left open.
     *
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     */
    private static function quietly(Closure $work): mixed
    {
        $level = ob_get_level();
        ob_start();
        try {
            return $work();
        } finally {
            // Down to where we started, not just one: a handler can leave a buffer open (or close ours).
            for ($open = ob_get_level(); $open > $level; $open--) {
                ob_end_clean();
            }
        }
    }
}

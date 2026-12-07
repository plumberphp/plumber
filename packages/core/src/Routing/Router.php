<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Routing;

use Closure;
use InvalidArgumentException;
use NandorDudas\Plumber\Http\Enum\Method;
use NandorDudas\Plumber\Routing\Contract\RouterInterface;
use NandorDudas\Plumber\Routing\Error\MethodNotAllowed;
use NandorDudas\Plumber\Routing\Error\RouteNotFound;
use NandorDudas\Plumber\Routing\ValueObject\RouteMatch;
use NandorDudas\Result\Result;
use Override;
use ReflectionClass;

use function NandorDudas\Result\err;
use function NandorDudas\Result\ok;

/**
 * Routes are matched in registration order; the first match wins.
 *
 * @phpstan-import-type Handler from Route
 * @phpstan-import-type MiddlewareSpec from Route
 */
final class Router implements RouterInterface
{
    /** @var list<Route> */
    public private(set) array $routes = [];

    private string $prefix = '';

    /** @var list<MiddlewareSpec> */
    private array $groupMiddleware = [];

    /**
     * @param Method|non-empty-list<Method> $methods
     * @param Handler $handler
     */
    public function map(Method|array $methods, string $path, Closure|array|string $handler): Route
    {
        $path = '/' . trim($this->prefix . '/' . trim($path, characters: '/'), characters: '/');
        $route = new Route(is_array($methods) ? $methods : [$methods], $path, $handler, $this->groupMiddleware);
        $this->routes[] = $route;

        return $route;
    }

    /** @param Handler $handler */
    public function get(string $path, Closure|array|string $handler): Route
    {
        return $this->map(Method::Get, $path, $handler);
    }

    /** @param Handler $handler */
    public function post(string $path, Closure|array|string $handler): Route
    {
        return $this->map(Method::Post, $path, $handler);
    }

    /** @param Handler $handler */
    public function put(string $path, Closure|array|string $handler): Route
    {
        return $this->map(Method::Put, $path, $handler);
    }

    /** @param Handler $handler */
    public function patch(string $path, Closure|array|string $handler): Route
    {
        return $this->map(Method::Patch, $path, $handler);
    }

    /** @param Handler $handler */
    public function delete(string $path, Closure|array|string $handler): Route
    {
        return $this->map(Method::Delete, $path, $handler);
    }

    /** @param Handler $handler */
    public function any(string $path, Closure|array|string $handler): Route
    {
        return $this->map(Method::cases(), $path, $handler);
    }

    /**
     * Routes registered inside $routes share the prefix and the middleware. Groups nest.
     *
     * @param Closure(self): void $routes
     * @param list<MiddlewareSpec> $middleware
     */
    public function group(string $prefix, Closure $routes, array $middleware = []): void
    {
        [$previousPrefix, $previousMiddleware] = [$this->prefix, $this->groupMiddleware];
        $this->prefix .= '/' . trim($prefix, characters: '/');
        $this->groupMiddleware = [...$this->groupMiddleware, ...$middleware];

        try {
            $routes($this);
        } finally {
            [$this->prefix, $this->groupMiddleware] = [$previousPrefix, $previousMiddleware];
        }
    }

    /**
     * Registers the #[Route] methods of the given controllers.
     *
     * @param class-string ...$controllers
     */
    public function controllers(string ...$controllers): void
    {
        foreach ($controllers as $controller) {
            foreach (new ReflectionClass($controller)->getMethods() as $method) {
                foreach ($method->getAttributes(Attribute\Route::class) as $attribute) {
                    $spec = $attribute->newInstance();
                    /** @var non-empty-string $name */
                    $name = $method->name;
                    $route = $this->map(
                        $spec->methods,
                        $spec->path,
                        [$controller, $name],
                    )->middleware(...$spec->middleware);
                    if ($spec->name !== null) {
                        $route->name($spec->name);
                    }
                }
            }
        }
    }

    #[\NoDiscard]
    #[Override]
    public function match(Method $method, string $path): Result
    {
        $allowed = [];
        foreach ($this->routes as $route) {
            $params = $route->matches($path);
            if ($params === null) {
                continue;
            }

            if ($route->allows($method)) {
                return ok(new RouteMatch($route, $params));
            }

            foreach ($route->methods as $routeMethod) {
                $allowed[$routeMethod->value] = $routeMethod;
            }
        }

        return err(
            $allowed === []
                ? new RouteNotFound($method, $path)
                : new MethodNotAllowed($method, $path, array_values($allowed)),
        );
    }

    #[Override]
    public function url(string $name, array $params = []): string
    {
        $route = array_find(
            $this->routes,
            static fn(Route $route): bool => $route->name === $name,
        ) ?? throw new InvalidArgumentException("No route is named {$name}.");

        return $route->url($params);
    }
}

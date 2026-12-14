<?php

declare(strict_types=1);

namespace Plumber\Routing;

use Closure;
use InvalidArgumentException;
use LogicException;
use Override;
use Plumber\Http\Enum\Method;
use Plumber\Result\Result;
use Plumber\Routing\Contract\RouterInterface;
use Plumber\Routing\Error\MethodNotAllowed;
use Plumber\Routing\Error\RouteNotFound;
use Plumber\Routing\Internal\CompiledMatcher;
use ReflectionClass;

use function Plumber\Result\err;
use function Plumber\Result\ok;

/**
 * The first registered route matching the method and path wins; lookups go through a compiled
 * matcher (rebuilt after registering a route). Their cost grows with the number of dynamic routes
 * sharing a literal prefix (all routes under a wildcard first segment share one), not with the total.
 *
 * @phpstan-import-type Handler from Route
 * @phpstan-import-type MiddlewareSpec from Route
 */
final class Router implements RouterInterface
{
    /** @var array<string, non-empty-list<Method>> */
    private const array ONE = [
        'GET' => [Method::Get],
        'HEAD' => [Method::Head],
        'POST' => [Method::Post],
        'PUT' => [Method::Put],
        'PATCH' => [Method::Patch],
        'DELETE' => [Method::Delete],
        'OPTIONS' => [Method::Options],
    ];

    /** @var list<Route> */
    public private(set) array $routes = [];

    private ?CompiledMatcher $matcher = null;

    private string $prefix = '';

    /** @var list<MiddlewareSpec> */
    private array $groupMiddleware = [];

    /**
     * @param Method|non-empty-list<Method> $methods
     * @param Handler $handler
     */
    public function map(Method|array $methods, string $path, Closure|array|string $handler): Route
    {
        $path = $this->prefix === ''
            ? '/' . trim($path, characters: '/')
            : '/' . trim($this->prefix . '/' . trim($path, characters: '/'), characters: '/');
        // One shared list per method instead of a new array per route.
        $route = new Route(
            is_array($methods) ? $methods : self::ONE[$methods->value],
            $path,
            $handler,
            $this->groupMiddleware,
        );
        $this->routes[] = $route;
        $this->matcher = null;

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
        $this->prefix = rtrim($this->prefix . '/' . trim($prefix, characters: '/'), characters: '/');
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
     *
     * @throws LogicException when a controller has no #[Route] method: every other attribute is ignored.
     */
    public function controllers(string ...$controllers): void
    {
        foreach ($controllers as $controller) {
            $registered = 0;
            foreach (new ReflectionClass($controller)->getMethods() as $method) {
                foreach ($method->getAttributes(Attribute\Route::class) as $attribute) {
                    ++$registered;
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

            // Plumber\Routing\Route, the registered route, shares its short name with the attribute.
            if ($registered === 0) {
                throw new LogicException(
                    "{$controller} has no #[Plumber\\Routing\\Attribute\\Route] method"
                    . ' (did you import Plumber\\Routing\\Route by mistake?).',
                );
            }
        }
    }

    #[\NoDiscard]
    #[Override]
    public function match(Method $method, string $path): Result
    {
        $this->matcher ??= new CompiledMatcher($this->routes);
        $matcher = $this->matcher;
        $found = $matcher->find($method, $path);
        if ($found !== null) {
            return ok($found);
        }

        $allowed = $matcher->any($path)
            ? array_values(array_filter(
                Method::cases(),
                static fn(Method $other): bool => $other !== $method && $matcher->find($other, $path) !== null,
            ))
            : [];

        return err(
            $allowed === [] ? new RouteNotFound($method, $path) : new MethodNotAllowed($method, $path, $allowed),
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

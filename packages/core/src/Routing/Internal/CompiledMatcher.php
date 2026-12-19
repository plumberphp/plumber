<?php

declare(strict_types=1);

namespace Plumber\Routing\Internal;

use Plumber\Http\Enum\Method;
use Plumber\Routing\RouteDefinition;
use Plumber\Routing\ValueObject\RouteMatch;

/**
 * One lazily built MethodTable per HTTP method; in worker mode built once per worker.
 *
 * @internal
 */
final class CompiledMatcher
{
    /** @var array<string, MethodTable> */
    private array $tables = [];

    /**
     * @param list<RouteDefinition> $routes in registration order
     */
    public function __construct(
        private readonly array $routes,
    ) {}

    public function find(Method $method, string $path): ?RouteMatch
    {
        if (!isset($this->tables[$method->value])) {
            $routes = array_filter($this->routes, static fn(RouteDefinition $route): bool => $route->allows($method));
            // Every route allows it (an API of GETs, say): its table is the one of all routes, shared, not rebuilt.
            $this->tables[$method->value] = count($routes) === count($this->routes)
                ? $this->all()
                : MethodTable::of($routes);
        }

        return $this->tables[$method->value]->find($path);
    }

    /**
     * Whether a route of any method matches: one lookup that rules out a 405 for most unmatched paths, instead of
     * one per method.
     */
    public function any(string $path): bool
    {
        return $this->all()->find($path) !== null;
    }

    private function all(): MethodTable
    {
        return $this->tables['*'] ??= MethodTable::of($this->routes);
    }
}

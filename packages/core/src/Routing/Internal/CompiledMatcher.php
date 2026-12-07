<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Routing\Internal;

use NandorDudas\Plumber\Http\Enum\Method;
use NandorDudas\Plumber\Routing\Route;
use NandorDudas\Plumber\Routing\ValueObject\RouteMatch;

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
     * @param list<Route> $routes in registration order
     */
    public function __construct(
        private readonly array $routes,
    ) {}

    public function find(Method $method, string $path): ?RouteMatch
    {
        $this->tables[$method->value] ??= MethodTable::of(array_filter(
            $this->routes,
            static fn(Route $route): bool => $route->allows($method),
        ));

        return $this->tables[$method->value]->find($path);
    }

    /**
     * Whether a route of any method matches: one lookup that rules out a 405 for most unmatched paths, instead of
     * one per method.
     */
    public function any(string $path): bool
    {
        $this->tables['*'] ??= MethodTable::of($this->routes);

        return $this->tables['*']->find($path) !== null;
    }
}

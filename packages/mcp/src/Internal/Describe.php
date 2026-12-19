<?php

declare(strict_types=1);

namespace Plumber\Mcp\Internal;

use Closure;
use Plumber\Http\Enum\Method;
use Plumber\Routing\RouteDefinition;
use Psr\Http\Server\MiddlewareInterface;
use ReflectionFunction;

/**
 * Routes, handlers and middleware as plain values an agent can read: a class handler by name, a closure by the file
 * and line it was written on.
 *
 * @internal used by AppTools
 *
 * @phpstan-type RouteInfo array{methods: list<string>, path: string, name: ?string, handler: string, middleware: list<string>}
 */
final class Describe
{
    /**
     * @return RouteInfo
     */
    public static function route(RouteDefinition $route): array
    {
        return [
            'methods' => array_map(static fn(Method $method): string => $method->value, $route->methods),
            'path' => $route->path,
            'name' => $route->name,
            'handler' => self::callable($route->handler),
            'middleware' => array_map(self::callable(...), $route->middleware),
        ];
    }

    /**
     * @param Closure|array{class-string, non-empty-string}|string|MiddlewareInterface $callable a handler or middleware
     */
    public static function callable(Closure|array|string|MiddlewareInterface $callable): string
    {
        return match (true) {
            is_string($callable) => $callable,
            is_array($callable) => "{$callable[0]}::{$callable[1]}",
            $callable instanceof Closure => self::closure($callable),
            default => $callable::class,
        };
    }

    private static function closure(Closure $closure): string
    {
        $function = new ReflectionFunction($closure);
        $file = $function->getFileName();

        return $file === false ? 'Closure' : sprintf('Closure at %s:%d', $file, (int) $function->getStartLine());
    }
}

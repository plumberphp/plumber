<?php

declare(strict_types=1);

namespace Plumber\Routing\Internal;

use LogicException;
use Plumber\Http\Enum\Method;
use Plumber\Routing\RouteDefinition;

/**
 * Refuses a route table with a route that is never reached or a name url() never finds: Router::compile() runs it
 * before building the matcher.
 *
 * It runs on every boot, so on every request in classic mode: per route it costs a lookup, plus a method comparison
 * when an earlier route has the same pattern (GET and POST on /items, say). Only a refused route walks the table
 * again, to name the route that hides it.
 *
 * @internal
 */
final class RouteTableCheck
{
    /**
     * @param list<RouteDefinition> $routes in registration order
     *
     * @throws LogicException for a route repeating the method and path pattern of an earlier one, or its name
     */
    public static function check(array $routes): void
    {
        /** @var array<string, list<Method>> $answered pattern => the methods the routes so far answer on it */
        $answered = [];
        /** @var array<string, RouteDefinition> $named */
        $named = [];
        foreach ($routes as $route) {
            // pattern(), inlined: this loop runs on every boot.
            $pattern = $route->isStatic ? $route->path : $route->compiled->pattern ?? $route->compiled->regex;
            $taken = $answered[$pattern] ?? null;
            if ($taken === null) {
                $answered[$pattern] = $route->methods;
            } else {
                foreach ($route->methods as $method) {
                    // As allows(): GET answers HEAD too, so a HEAD route behind a GET route is never reached.
                    if (
                        in_array($method, $taken, strict: true)
                        || $method === Method::Head && in_array(Method::Get, $taken, strict: true)
                    ) {
                        self::refuseUnreachable($route, $method, $routes);
                    }
                }

                $answered[$pattern] = [...$taken, ...$route->methods];
            }

            if ($route->name === null) {
                continue;
            }

            $other = $named[$route->name] ?? null;
            if ($other !== null) {
                throw new LogicException(sprintf(
                    'Two routes are named "%s" (%s and %s): url() would only ever find the first.',
                    $route->name,
                    $other->path,
                    $route->path,
                ));
            }

            $named[$route->name] = $route;
        }
    }

    /**
     * A static route is found by its text; comparing it as text keeps its regex unbuilt. A dynamic one compares by
     * its positional pattern, so /users/{id} and /users/{uid} are the same route.
     */
    private static function pattern(RouteDefinition $route): string
    {
        return $route->isStatic ? $route->path : $route->compiled->pattern ?? $route->compiled->regex;
    }

    /**
     * @param list<RouteDefinition> $routes the whole table, $route included
     *
     * @throws LogicException naming the first earlier route on the same pattern that answers $method
     */
    private static function refuseUnreachable(RouteDefinition $route, Method $method, array $routes): never
    {
        $pattern = self::pattern($route);
        $other = array_find(
            array_slice($routes, offset: 0, length: (int) array_search($route, $routes, strict: true)),
            static fn(RouteDefinition $e): bool => self::pattern($e) === $pattern && $e->allows($method),
        ) ?? throw new LogicException("{$method->value} {$route->path} is never reached.");

        throw new LogicException(sprintf(
            '%s %s is never reached: %s %s, registered before it, answers the same requests.',
            $method->value,
            $route->path,
            implode('|', array_map(static fn(Method $m): string => $m->value, $other->methods)),
            $other->path,
        ));
    }
}

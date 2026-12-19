<?php

declare(strict_types=1);

namespace Plumber\Routing\Internal;

use Plumber\Routing\RouteDefinition;
use Plumber\Routing\ValueObject\RouteMatch;

/**
 * The routes of one HTTP method, indexed for lookup: static paths in a hash map, dynamic routes partitioned by
 * their literal prefix, the segments before the first placeholder (`/api/v1/users/{id}` → "api/v1/users",
 * `/{slug}` → ""). A route only matches paths that start with its prefix, so a lookup tries the partitions of
 * the path's own prefixes and nothing else. It returns what trying the routes in registration order would:
 * the lowest index wins.
 *
 * @internal
 *
 * @phpstan-import-type Entry from Partition
 */
final readonly class MethodTable
{
    /**
     * @param array<string, int> $static path => index of the first static route with that path: an int per route,
     *                                   not an [index, route] pair, which would cost an array each
     * @param array<int, RouteDefinition> $routes the routes of $static, by index
     * @param array<string, Partition> $partitions by literal prefix
     * @param int $depth the most segments in a prefix: a request path's deeper prefixes have no partition
     */
    private function __construct(
        private array $static,
        private array $routes,
        private array $partitions,
        private int $depth,
    ) {}

    /**
     * @param array<int, RouteDefinition> $routes the routes allowing this method, keyed by registration index
     */
    public static function of(array $routes): self
    {
        $static = [];
        $partitions = [];
        foreach ($routes as $index => $route) {
            if ($route->isStatic) {
                $static[$route->path] ??= $index;
            } else {
                $partitions[self::prefix($route->path)][] = [$index, $route];
            }
        }

        // A numeric prefix ("2024") is an int key by now.
        $depth = max([0, ...array_map(self::depth(...), array_map(strval(...), array_keys($partitions)))]);

        return new self($static, $routes, array_map(Partition::of(...), $partitions), $depth);
    }

    public function find(string $path): ?RouteMatch
    {
        $index = $this->static[$path] ?? null;
        $best = $index === null ? null : [$index, new RouteMatch($this->routes[$index], [])];
        if ($this->partitions === []) {
            return $best[1] ?? null;
        }

        foreach (self::prefixes($path, $this->depth) as $prefix) {
            $found = ($this->partitions[$prefix] ?? null)?->find($path, $best[0] ?? PHP_INT_MAX);
            if ($found !== null) {
                $best = $found;
            }
        }

        return $best[1] ?? null;
    }

    /**
     * The segments before the first one holding a placeholder. Every path the route matches starts with them and
     * a slash or its end: the slash after them is literal or opens an optional placeholder.
     */
    private static function prefix(string $path): string
    {
        $literal = [];
        foreach (explode('/', substr($path, offset: 1)) as $segment) {
            if (str_contains($segment, '{')) {
                break;
            }

            $literal[] = $segment;
        }

        return implode('/', $literal);
    }

    private static function depth(string $prefix): int
    {
        return $prefix === '' ? 0 : substr_count($prefix, needle: '/') + 1;
    }

    /**
     * The segment-aligned prefixes of a request path, up to $depth segments: "/a/b" → "", "a", "a/b". Never more:
     * every prefix is a copy of the path's start, so all of a deep path's ("/a/a/a…") would take memory quadratic
     * in its length, hundreds of MiB for a 64 KiB path.
     *
     * @return list<string>
     */
    private static function prefixes(string $path, int $depth): array
    {
        $prefixes = [''];
        $offset = 1;
        while ($offset < strlen($path) && count($prefixes) <= $depth) {
            $slash = strpos($path, needle: '/', offset: $offset);
            $prefixes[] = substr($path, offset: 1, length: ($slash === false ? strlen($path) : $slash) - 1);
            if ($slash === false) {
                break;
            }

            $offset = $slash + 1;
        }

        return $prefixes;
    }
}

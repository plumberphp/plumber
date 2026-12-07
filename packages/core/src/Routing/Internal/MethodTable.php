<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Routing\Internal;

use NandorDudas\Plumber\Routing\Route;
use NandorDudas\Plumber\Routing\ValueObject\RouteMatch;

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
     * @param array<string, Entry> $static
     * @param array<string, Partition> $partitions by literal prefix
     */
    private function __construct(
        private array $static,
        private array $partitions,
    ) {}

    /**
     * @param array<int, Route> $routes the routes allowing this method, keyed by registration index
     */
    public static function of(array $routes): self
    {
        $static = [];
        $partitions = [];
        foreach ($routes as $index => $route) {
            if ($route->compiled->isStatic()) {
                $static[$route->path] ??= [$index, $route];
            } else {
                $partitions[self::prefix($route->path)][] = [$index, $route];
            }
        }

        return new self($static, array_map(Partition::of(...), $partitions));
    }

    public function find(string $path): ?RouteMatch
    {
        $static = $this->static[$path] ?? null;
        $best = $static === null ? null : [$static[0], new RouteMatch($static[1], [])];
        if ($this->partitions === []) {
            return $best[1] ?? null;
        }

        foreach (self::prefixes($path) as $prefix) {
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

    /**
     * Every segment-aligned prefix of a request path: "/a/b" → "", "a", "a/b".
     *
     * @return list<string>
     */
    private static function prefixes(string $path): array
    {
        $prefixes = [''];
        $offset = 1;
        while ($offset < strlen($path)) {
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

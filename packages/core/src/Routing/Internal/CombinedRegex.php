<?php

declare(strict_types=1);

namespace Plumber\Routing\Internal;

use Plumber\Routing\RouteDefinition;

/**
 * Up to Partition::CHUNK_SIZE routes of one partition as one regex, each alternative tagged (*MARK:n) with its
 * position. Two lists and an object rather than a list of [index, route] pairs: an array costs at least 184 bytes.
 *
 * @internal
 */
final readonly class CombinedRegex
{
    /**
     * @param list<int> $indexes registration index of each route, ascending
     * @param list<RouteDefinition> $routes
     */
    public function __construct(
        public string $regex,
        public array $indexes,
        public array $routes,
    ) {}
}

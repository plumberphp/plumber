<?php

declare(strict_types=1);

namespace Plumber\Routing\ValueObject;

use Plumber\Routing\RouteDefinition;

final readonly class RouteMatch
{
    /**
     * @param array<string, string> $params
     */
    public function __construct(
        public RouteDefinition $route,
        public array $params,
    ) {}
}

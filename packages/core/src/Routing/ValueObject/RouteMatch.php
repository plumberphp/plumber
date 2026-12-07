<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Routing\ValueObject;

use NandorDudas\Plumber\Routing\Route;

final readonly class RouteMatch
{
    /**
     * @param array<string, string> $params
     */
    public function __construct(
        public Route $route,
        public array $params,
    ) {}
}

<?php

declare(strict_types=1);

namespace Plumber\Routing\Error;

use Plumber\Http\Enum\Method;

final readonly class RouteNotFound
{
    public function __construct(
        public Method $method,
        public string $path,
    ) {}
}
